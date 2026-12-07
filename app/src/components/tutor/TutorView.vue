<template>
  <div class="tutor-view">
    <h2 class="tutor-view__title">{{ t('learning', 'Tutor') }}</h2>

    <AiConsentPrompt
      v-if="showConsent"
      source="dialog"
      @granted="handleConsentGranted"
      @declined="handleConsentDeclined"
      @unavailable="handleConsentUnavailable" />

    <p v-if="loading" class="tutor-view__quiet" role="status">{{ t('learning', 'Loading the tutor …') }}</p>

    <!-- A graded exam locks the tutor; nothing else is offered meanwhile. -->
    <p v-else-if="locked" class="tutor-view__quiet" role="status">
      {{ t('learning', 'A graded exam is running. The tutor pauses until it is finished.') }}
    </p>

    <template v-else-if="!state || !state.available">
      <p class="tutor-view__quiet" role="status">{{ unavailableText }}</p>
      <button
        v-if="state && state.reason === 'consent_required'"
        type="button"
        class="tutor-btn tutor-btn--primary"
        @click="openConsent(null)">
        {{ t('learning', 'Review the AI consent') }}
      </button>
    </template>

    <template v-else>
      <p v-if="notice" class="tutor-view__notice" role="status" dir="auto">{{ notice }}</p>

      <TutorSummary v-if="summary" :summary="summary" @restart="restart" />

      <template v-else-if="session">
        <TutorSessionStart :goal="goal" compact />
        <TutorCard
          v-if="card"
          :card="card"
          :phase="phase"
          :hints-left="hintsLeft"
          :progress="progress"
          :busy="busy"
          :gamification="!!state.gamification_enabled"
          :result="result"
          :eliminated="eliminated"
          @submit-free="submitFree"
          @submit-choice="submitChoice"
          @hint="requestHint"
          @self-assess="assess"
          @next="nextCard" />
        <TutorTranscript :entries="transcript" />
        <TutorComposer v-if="card" :disabled="busy" @send="sendMessage" />
        <button type="button" class="tutor-btn" :disabled="busy" @click="finish">
          {{ t('learning', 'End session') }}
        </button>
      </template>

      <template v-else>
        <p v-if="!state.courses.length" class="tutor-view__quiet">
          {{ t('learning', 'None of your courses has the tutor switched on.') }}
        </p>
        <TutorSessionStart
          v-else
          :courses="state.courses"
          :open-session="state.open_session || null"
          :weak-objectives="weakObjectives"
          :busy="busy"
          @start="start"
          @resume="resume" />
      </template>
    </template>
  </div>
</template>

<script>
import { t } from '@nextcloud/l10n'
import AiConsentPrompt from '../AiConsentPrompt.vue'
import TutorSessionStart from './TutorSessionStart.vue'
import TutorCard from './TutorCard.vue'
import TutorTranscript from './TutorTranscript.vue'
import TutorComposer from './TutorComposer.vue'
import TutorSummary from './TutorSummary.vue'
import { useOptionalVirtuProfStore } from '../../stores/virtuProfStore.js'
import {
  getState, startSession, getSession, callTool, sendTurn, selfAssess, endSession, newCallId, tutorErrorInfo,
  tutorTabVisible,
} from '../../services/TutorService.js'

let entryCounter = 0

/**
 * The tutor page. The server owns the session: this component loads the state, starts or resumes
 * a session and shows the phase the server reports. It never decides whether an answer is right
 * or whether the solution may be shown.
 */
export default {
  name: 'TutorView',
  components: { AiConsentPrompt, TutorSessionStart, TutorCard, TutorTranscript, TutorComposer, TutorSummary },
  emits: ['availability-change'],
  data() {
    return {
      loading: true,
      state: null,
      session: null,
      goal: null,
      card: null,
      phase: '',
      hintsLeft: 0,
      progress: null,
      result: null,
      eliminated: [],
      transcript: [],
      summary: null,
      busy: false,
      locked: false,
      notice: '',
      showConsent: false,
      pending: null,
      weakObjectives: [],
      store: useOptionalVirtuProfStore(),
    }
  },
  computed: {
    examMode() {
      return !!this.store?.examMode
    },
    unavailableText() {
      const reason = this.state?.reason
      if (reason === 'disabled') return t('learning', 'The tutor is switched off.')
      if (reason === 'ai_unavailable') return t('learning', 'The AI is not available right now.')
      if (reason === 'consent_required') return t('learning', 'The tutor needs your consent to use the AI.')
      if (reason === 'exam_active') return t('learning', 'A graded exam is running. The tutor pauses until it is finished.')
      return t('learning', 'The tutor could not be loaded.')
    },
  },
  watch: {
    // A counting exam started elsewhere in the app: end the session locally; the server refuses with 423 anyway.
    examMode(active) {
      if (active) {
        this.lock()
      } else if (this.locked) {
        this.locked = false
        this.loadState()
      }
    },
  },
  async mounted() {
    if (this.examMode) {
      this.locked = true
    }
    await this.loadState()
  },
  methods: {
    t,
    async loadState() {
      try {
        this.state = await getState()
      } catch (e) {
        this.state = { available: false, reason: 'error', courses: [] }
      } finally {
        this.loading = false
      }
      if (this.state.open_session?.goal?.weak_objectives) {
        this.weakObjectives = this.state.open_session.goal.weak_objectives
      }
      this.$emit('availability-change', tutorTabVisible(this.state))
      if (this.state.reason === 'exam_active') {
        this.lock()
      }
    },
    lock() {
      this.locked = true
      this.session = null
      this.card = null
      this.summary = null
      this.pending = null
    },
    resetSession() {
      this.session = null
      this.goal = null
      this.card = null
      this.phase = ''
      this.hintsLeft = 0
      this.progress = null
      this.result = null
      this.eliminated = []
      this.transcript = []
      this.summary = null
      this.notice = ''
    },
    addEntry(role, text) {
      entryCounter += 1
      this.transcript.push({ id: entryCounter, role, text })
    },
    applyState(state) {
      if (!state) return
      this.phase = state.phase
      this.hintsLeft = state.hints_left
      this.progress = state.progress
    },

    // One server call at a time. `retry` is what to run again once a missing consent is granted.
    async guard(action, retry) {
      if (this.busy) return
      this.busy = true
      this.notice = ''
      try {
        await action()
      } catch (e) {
        await this.handleError(e, retry)
      } finally {
        this.busy = false
      }
    },
    async handleError(e, retry) {
      const { status, error } = tutorErrorInfo(e)
      if (status === 423) {
        this.lock()
        this.locked = true
      } else if (status === 403) {
        this.openConsent(retry || null)
      } else if (status === 503) {
        this.notice = t('learning', 'The AI is not available right now.')
      } else if (status === 429) {
        this.notice = t('learning', 'Please wait a moment.')
      } else if (status === 422) {
        this.notice = t('learning', 'That answer is not clear. Pick one of the options or write a letter such as "B".')
      } else if (status === 409 && this.session) {
        if (error === 'hint_unavailable') {
          this.hintsLeft = 0
        }
        await this.refreshCard()
      } else {
        this.notice = t('learning', 'Something went wrong. Please try again.')
      }
    },

    // consent: the pending action runs once the consent is stored
    openConsent(retry) {
      this.pending = retry
      this.showConsent = true
    },
    async handleConsentGranted() {
      this.showConsent = false
      const retry = this.pending
      this.pending = null
      await this.loadState()
      if (retry && this.state?.available) {
        await retry()
      }
    },
    handleConsentDeclined() {
      this.showConsent = false
      this.pending = null
    },
    handleConsentUnavailable() {
      this.showConsent = false
      this.pending = null
      this.notice = t('learning', 'The AI is not available right now.')
    },

    // session
    async start(payload) {
      const run = () => this.guard(async () => {
        this.resetSession()
        const response = await startSession(payload)
        this.session = response.session
        this.goal = response.session.goal
        this.phase = response.session.phase
        this.weakObjectives = response.session.goal?.weak_objectives || []
        await this.fetchNextCard()
      }, run)
      await run()
    },
    async resume(id) {
      const run = () => this.guard(async () => {
        this.resetSession()
        const response = await getSession(id)
        this.session = response.session
        this.goal = response.session.goal
        this.phase = response.session.phase
        this.progress = response.progress
        // The state envelope of a resumed card carries no hint counter; the server refuses a fourth hint.
        this.hintsLeft = 3
        if (response.card && response.card.questionId) {
          this.card = response.card
        } else {
          await this.fetchNextCard()
        }
      }, run)
      await run()
    },
    async refreshCard() {
      const response = await getSession(this.session.id)
      this.phase = response.session.phase
      this.progress = response.progress
      this.card = response.card && response.card.questionId ? response.card : this.card
    },
    async fetchNextCard() {
      const response = await callTool(this.session.id, newCallId(), 'next_card', {})
      await this.applyTool(response.name, response.result, response.state)
    },
    async nextCard() {
      const run = () => this.guard(() => this.fetchNextCard(), run)
      await run()
    },
    async applyTool(name, result, state, { echoHint = true } = {}) {
      this.applyState(state)
      if (name === 'next_card') {
        this.result = null
        this.eliminated = []
        if (result.card) {
          this.card = result.card
        } else {
          this.card = null
          this.notice = t('learning', 'Nothing is due right now. You can end the session.')
        }
      } else if (name === 'check_answer') {
        if (result.stage === 'recall_noted') {
          this.card = { ...this.card, options: result.options }
        } else if (result.needs_review) {
          this.card = { ...this.card, model_answer: result.model_answer, explanation: result.explanation }
        } else {
          this.result = result
          // The server unlocked the solution: fetch the card with it.
          await this.refreshCard()
        }
      } else if (name === 'give_hint') {
        if (echoHint && result.text) {
          this.addEntry('tutor', result.text)
        }
        if (result.kind === 'eliminate' && result.eliminated) {
          this.eliminated = [...this.eliminated, result.eliminated]
        }
        this.hintsLeft = result.hints_left ?? this.hintsLeft
      }
    },
    async runTool(name, args, learnerText) {
      const run = () => this.guard(async () => {
        if (learnerText) {
          this.addEntry('learner', learnerText)
        }
        const response = await callTool(this.session.id, newCallId(), name, args)
        await this.applyTool(response.name, response.result, response.state)
      }, run)
      await run()
    },
    submitFree(answer) {
      return this.runTool('check_answer', { answer }, answer)
    },
    submitChoice({ answer, confidence }) {
      return this.runTool('check_answer', { answer, confidence }, answer)
    },
    requestHint() {
      return this.runTool('give_hint', {}, '')
    },
    async assess(verdict) {
      const run = () => this.guard(async () => {
        const response = await selfAssess(this.session.id, verdict)
        this.result = response.result
        this.applyState(response.state)
      }, run)
      await run()
    },
    async sendMessage(message) {
      const run = () => this.guard(async () => {
        const history = this.transcript
          .filter((e) => e.role === 'learner' || e.role === 'tutor')
          .slice(-8)
          .map((e) => ({ role: e.role, text: e.text.slice(0, 300) }))
        this.addEntry('learner', message)
        const response = await sendTurn(this.session.id, { callId: newCallId(), message, history })
        if (response.routed_tool) {
          // A hint's text is also the reply; do not show it twice.
          await this.applyTool(response.routed_tool.name, response.routed_tool.result, response.state, { echoHint: false })
        }
        this.applyState(response.state)
        this.addEntry('tutor', response.reply.text)
        if (response.reply.reason === 'rate_limit' || response.reply.reason === 'fallback') {
          this.notice = t('learning', 'AI daily limit reached – cards continue without explanations.')
        }
      }, run)
      await run()
    },
    async finish() {
      const run = () => this.guard(async () => {
        const response = await endSession(this.session.id)
        this.summary = response.summary
        this.card = null
        this.session = null
      }, run)
      await run()
    },
    async restart() {
      this.resetSession()
      await this.loadState()
    },
  },
}
</script>

<style scoped>
.tutor-view { display: flex; flex-direction: column; gap: 16px; padding: 16px; max-width: 760px; }
.tutor-view__title { margin: 0; }
.tutor-view__quiet { color: var(--color-text-maxcontrast); }
.tutor-view__notice { padding: 8px 12px; border-radius: var(--border-radius-large); background: var(--color-background-dark); }
.tutor-btn {
  align-self: flex-start; min-height: 44px; padding: 6px 16px; border-radius: var(--border-radius-element, 8px);
  border: 1px solid var(--color-border-maxcontrast); background: var(--color-main-background);
  color: var(--color-main-text); cursor: pointer;
}
.tutor-btn--primary { background: var(--color-primary-element); color: var(--color-primary-element-text); border-color: transparent; }
.tutor-btn.tutor-btn--primary:hover, .tutor-btn.tutor-btn--primary:focus { background: var(--color-primary-element-hover); color: var(--color-primary-element-text); }
.tutor-btn:disabled { opacity: 0.5; cursor: not-allowed; }
</style>
