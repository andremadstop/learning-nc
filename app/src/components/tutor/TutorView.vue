<template>
  <div class="tutor-view" :class="{ 'tutor-view--wide': !!session && !summary }" @keydown.esc="stopSpeaking">
    <h2 class="tutor-view__title">{{ t('learning', 'Tutor') }}</h2>
    <p v-if="state && state.available" class="tutor-view__ai-note">
      {{ t('learning', 'AI tutor — answers can be wrong.') }}
    </p>
    <p v-if="state && state.available" class="tutor-view__profile-link">
      <button type="button" class="tutor-view__link" @click="openTutorProfile">
        {{ t('learning', 'What the tutor knows about me') }}
      </button>
    </p>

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
      <NcButton
        v-if="state && state.reason === 'consent_required'"
        type="button"
        class="tutor-view__btn"
        @click="openConsent(null)" variant="primary">
        {{ t('learning', 'Review the AI consent') }}
      </NcButton>
    </template>

    <template v-else>
      <p v-if="notice" class="tutor-view__notice" role="status" dir="auto">{{ notice }}</p>

      <TutorSummary v-if="summary" :summary="summary" @restart="restart" />

      <template v-else-if="session">
        <TutorSessionStart :goal="goal" compact />
        <div class="tutor-view__stage" :class="{ 'tutor-view__stage--split': !!card && hasSide }">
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
        <div class="tutor-view__side" :class="{ 'tutor-view__side--empty': !hasSide }">
          <TutorMaterialChips :items="materialItems" :busy="busy" @open="openMaterial" />
          <TutorMaterialPanel
            v-if="materialAction"
            :action="materialAction"
            @close="closeMaterial" />
          <TutorTranscript :entries="transcript" />
        </div>
        </div>
        <TutorComposer
          v-if="card"
          :disabled="busy"
          :busy="busy"
          :voice="voice"
          :speaker="speaker"
          :speaking="speaking"
          @send="sendMessage"
          @stop="stopSpeaking"
          @listen-start="onListenStart"
          @listen-end="onListenEnd" />
        <NcButton type="button" class="tutor-view__btn" :disabled="busy" @click="finish" variant="secondary">
          {{ t('learning', 'End session') }}
        </NcButton>
      </template>

      <template v-else>
        <p v-if="!state.courses?.length" class="tutor-view__quiet">
          {{ t('learning', 'None of your courses has the tutor switched on.') }}
        </p>
        <TutorSessionStart
          v-else
          :courses="state.courses || []"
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
import { toRaw, defineAsyncComponent } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import AiConsentPrompt from '../AiConsentPrompt.vue'
import TutorSessionStart from './TutorSessionStart.vue'
import TutorCard from './TutorCard.vue'
import TutorTranscript from './TutorTranscript.vue'
import TutorComposer from './TutorComposer.vue'
import TutorSummary from './TutorSummary.vue'
import TutorMaterialChips from './TutorMaterialChips.vue'
import { normalizeMaterialItems, normalizeUiAction, routeForNavigate } from '../../utils/tutorUiAction.js'
import { setTutorReturn, takeTutorReturn, clearTutorReturn } from '../../utils/tutorReturn.js'
import { useOptionalVirtuProfStore } from '../../stores/virtuProfStore.js'
import { TUTOR_PROFILE_SECTION } from '../../utils/telosProfile.js'
import { createSpeaker, isTtsSupported } from '../../utils/speech.js'
import { cardSpeechText, stripMarkdown } from '../../utils/speechText.js'
import {
  getState, startSession, getSession, callTool, sendTurn, selfAssess, endSession, newCallId, tutorErrorInfo,
  tutorTabVisible,
} from '../../services/TutorService.js'

let entryCounter = 0
const SPEAKING_POLL_MS = 300

/**
 * The tutor page. The server owns the session: this component loads the state, starts or resumes
 * a session and shows the phase the server reports. It never decides whether an answer is right
 * or whether the solution may be shown.
 */
export default {
  name: 'TutorView',
  components: {
    NcButton, AiConsentPrompt, TutorSessionStart, TutorCard, TutorTranscript, TutorComposer, TutorSummary, TutorMaterialChips,
    TutorMaterialPanel: defineAsyncComponent(() => import('./TutorMaterialPanel.vue')),
  },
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
      speaking: false,
      weakObjectives: [],
      materialItems: [],
      materialAction: null,
      store: useOptionalVirtuProfStore(),
    }
  },
  computed: {
    voice() {
      return this.state?.voice || {}
    },
    voiceLang() {
      return this.voice.voice_lang || (typeof navigator !== 'undefined' && navigator.language) || 'de-DE'
    },
    speaker() {
      return this.getSpeaker()
    },
    voiceVersion() {
      return this.store?.voiceSettingsVersion || 0
    },
    lastEntry() {
      return this.transcript[this.transcript.length - 1] || null
    },
    // The side column only exists when it has something to show; otherwise the card uses the full width.
    hasSide() {
      return this.materialItems.length > 0 || !!this.materialAction || this.transcript.length > 0
    },
    cardId() {
      return this.card?.questionId ?? null
    },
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
    // Voice settings changed elsewhere in the app: reload only the voice block.
    voiceVersion(value, oldValue) {
      if (value !== oldValue && value !== 0) {
        this.reloadVoice()
      }
    },
    // Each tutor answer is read once (a trim or re-render can make an old one the last entry again).
    lastEntry(entry) {
      if (!entry || entry.role !== 'tutor' || entry.speakable !== true || !this.voice.tts_enabled) {
        return
      }
      const raw = toRaw(entry)
      if (this.spokenEntries.has(raw)) {
        return
      }
      this.spokenEntries.add(raw)
      this.speakSegments([{ text: stripMarkdown(entry.text), lang: this.voiceLang }])
    },
    cardId(id) {
      if (id === null || !this.voice.tts_enabled) {
        return
      }
      this.speakSegments([{ text: cardSpeechText(this.card), lang: this.card.lang || this.card.language || this.voiceLang }], 1)
    },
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
  created() {
    // not reactive on purpose
    this.spokenEntries = new WeakSet()
    this.queuedMessages = []
    this.micOpen = false
    this.consentRetry = false
  },
  beforeUnmount() {
    this._segQueue = null
    this.stopPolling()
    this._speaker?.cancel()
  },
  async mounted() {
    if (this.examMode) {
      this.locked = true
    }
    // Back from a view the tutor opened: pick the open session up again.
    const back = takeTutorReturn()
    await this.loadState()
    if (back && this.state?.open_session?.id === back) {
      await this.resume(back)
    }
  },
  methods: {
    openTutorProfile() {
      this.$router?.push({ name: 'settings', query: { section: TUTOR_PROFILE_SECTION } })
    },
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
    async reloadVoice() {
      try {
        const fresh = await getState()
        if (fresh?.voice && this.state) {
          this.state = { ...this.state, voice: fresh.voice }
        }
      } catch (e) {
        // keep the current settings
      }
      if (!this.voice.tts_enabled) {
        this.stopSpeaking()
      }
    },
    getSpeaker() {
      if (!this._speaker) {
        this._speaker = createSpeaker({ lang: this.voiceLang })
      }
      return this._speaker
    },
    // Segments that become speakable in the same update are spoken in one call (reply first, then
    // the card), so they do not cancel each other. A later, separate call still interrupts.
    speakSegments(segments, order = 0) {
      const parts = segments.filter((s) => s.text).map((s) => ({ ...s, order }))
      // The microphone is open: reading aloud now would be recognised as the learner's own words.
      if (this.micOpen || !isTtsSupported() || parts.length === 0) {
        return
      }
      const first = !this._segQueue
      this._segQueue = [...(this._segQueue || []), ...parts]
      if (first) {
        this.$nextTick(() => {
          const queue = (this._segQueue || [])
            .map((s, i) => ({ s, i }))
            .sort((a, b) => a.s.order - b.s.order || a.i - b.i)
            .map(({ s }) => ({ text: s.text, lang: s.lang }))
          this._segQueue = null
          if (queue.length === 0) {
            return
          }
          // Something is still being read (the reply, before a card that arrives after a further
          // await): wait for it instead of cutting it off. A new user turn calls stopSpeaking() first.
          if (this.speaking && this._speaker?.speaking()) {
            this._deferred = [...(this._deferred || []), ...queue]
            this.startPolling()
            return
          }
          this.getSpeaker().speak(queue)
          this.speaking = true
          this.startPolling()
        })
      }
    },
    onListenStart() {
      this.micOpen = true
      this.stopSpeaking()
    },
    onListenEnd() {
      this.micOpen = false
    },
    stopSpeaking() {
      this._segQueue = null
      this._deferred = null
      this._speaker?.cancel()
      this.speaking = false
      this.stopPolling()
    },
    startPolling() {
      if (this._pollTimer) {
        return
      }
      this._pollTimer = setInterval(() => {
        if (!this._speaker?.speaking()) {
          const next = this._deferred
          this._deferred = null
          if (next && next.length) {
            this._speaker.speak(next)
            return
          }
          this.speaking = false
          this.stopPolling()
        }
      }, SPEAKING_POLL_MS)
    },
    stopPolling() {
      clearInterval(this._pollTimer)
      this._pollTimer = null
    },
    lock() {
      this.micOpen = false
      this.queuedMessages = []
      this.stopSpeaking()
      this.materialAction = null
      this.materialItems = []
      this.locked = true
      this.session = null
      this.card = null
      this.summary = null
      this.pending = null
    },
    resetSession() {
      this.micOpen = false
      this.queuedMessages = []
      this.stopSpeaking()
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
      this.materialItems = []
      this.materialAction = null
    },
    addEntry(role, text, extra = {}) {
      entryCounter += 1
      this.transcript.push({ id: entryCounter, role, text, ...extra })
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
        // Messages that arrived while a request ran go out in order, one per finished request.
        const [queued, ...rest] = this.queuedMessages
        this.queuedMessages = rest
        if (queued) {
          if (this.session && this.card) {
            this.$nextTick(() => this.sendMessage(queued))
          } else if (!this.locked) {
            // no card to answer on: do not lose the text silently
            this.notice = t('learning', 'Your message was not sent: {text}', { text: queued }, undefined, { escape: false, sanitize: false })
            this.queuedMessages = []
          }
        }
      }
    },
    async handleError(e, retry) {
      const { status, error } = tutorErrorInfo(e)
      if (status === 423) {
        this.lock()
        this.locked = true
      } else if (status === 403) {
        // Only a missing consent can be fixed by the dialog, and only once: a 403 after a fresh grant
        // (or 'course_closed') would loop dialog -> granted -> retry -> 403 until the rate limit.
        if (error === 'consent_required' && !this.consentRetry) {
          this.openConsent(retry || null)
        } else {
          await this.endLocally(error === 'course_closed'
            ? t('learning', 'The tutor is no longer available in this course. The session has ended.')
            : t('learning', 'This tutor session has ended. You can start a new one.'))
        }
      } else if (status === 404 && error === 'not_found' && this.session) {
        // the session or its scope is gone (pool locked, left the course): every further call fails
        await this.endLocally(t('learning', 'This tutor session has ended. You can start a new one.'))
      } else if (status === 409 && error === 'session_closed') {
        // closed on the server (expired, stale consent): refreshing the card would only fail again
        await this.endLocally(t('learning', 'This tutor session has ended. You can start a new one.'))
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
      // The server no longer offers the running session (its consent is from before a revocation):
      // retrying on it cannot succeed.
      if (this.session && this.state?.available && this.state.open_session?.id !== this.session.id) {
        await this.endLocally(t('learning', 'This tutor session has ended. You can start a new one.'))
        return
      }
      if (retry && this.state?.available) {
        this.consentRetry = true
        try {
          await retry()
        } finally {
          this.consentRetry = false
        }
      }
    },
    // The session cannot go on: drop it, reload what the server offers now and say why.
    async endLocally(text) {
      this.resetSession()
      await this.loadState()
      this.notice = text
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
          await this.refreshSuggestions()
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
      const run = () => this.guard(() => {
        this.stopSpeaking()
        return this.fetchNextCard()
      }, run)
      await run()
    },
    async applyTool(name, result, state, { echoHint = true } = {}) {
      this.applyState(state)
      if (name === 'next_card') {
        this.result = null
        this.eliminated = []
        this.materialItems = []
        this.materialAction = null
        if (result.card) {
          this.card = result.card
          await this.refreshSuggestions()
        } else {
          this.card = null
          this.notice = t('learning', 'Nothing is due right now. You can end the session.')
        }
      } else if (name === 'check_answer') {
        if (result.stage === 'recall_noted') {
          this.card = { ...this.card, options: result.options }
        } else if (result.needs_review) {
          this.card = { ...this.card, model_answer: result.model_answer, explanation: result.explanation }
          await this.refreshSuggestions()
        } else {
          this.result = result
          // The server unlocked the solution: fetch the card with it.
          await this.refreshCard()
          await this.refreshSuggestions()
        }
      } else if (name === 'give_hint') {
        if (echoHint && result.text) {
          this.addEntry('tutor', result.text, { speakable: true })
        }
        if (result.kind === 'eliminate' && result.eliminated) {
          this.eliminated = [...this.eliminated, result.eliminated]
        }
        this.hintsLeft = result.hints_left ?? this.hintsLeft
      } else if (name === 'suggest_material') {
        this.materialItems = normalizeMaterialItems(result?.items)
      }
      // Whatever the server asks the page to show or open; null (unknown, unsafe) does nothing.
      const action = normalizeUiAction(result?.ui_action)
      if (action) {
        this.applyUiAction(action)
      }
    },
    // Chips are optional: only a locked exam matters, everything else stays silent.
    async refreshSuggestions() {
      if (!this.session) return
      try {
        const response = await callTool(this.session.id, newCallId(), 'suggest_material', {})
        this.materialItems = normalizeMaterialItems(response?.result?.items)
      } catch (e) {
        if (tutorErrorInfo(e).status === 423) {
          this.lock()
        }
      }
    },
    openMaterial(ref) {
      this._materialTrigger = document.activeElement
      const run = () => this.guard(async () => {
        try {
          const response = await callTool(this.session.id, newCallId(), 'show_material', { ref })
          await this.applyTool(response.name, response.result, response.state)
        } catch (e) {
          const { status } = tutorErrorInfo(e)
          if (status === 404) {
            this.materialItems = this.materialItems.filter((i) => i.ref !== ref)
            this.notice = t('learning', 'This material is no longer available.')
            return
          }
          if (status === 409) {
            // no card refresh for material: just say it did not work
            this.notice = t('learning', 'Something went wrong. Please try again.')
            return
          }
          throw e
        }
      }, run)
      return run()
    },
    // Closing must not drop focus to <body>: back to the chip that opened it, else the chips heading.
    closeMaterial() {
      this.materialAction = null
      const trigger = this._materialTrigger
      this._materialTrigger = null
      this.$nextTick(() => {
        const el = trigger && trigger.isConnected ? trigger : this.$el.querySelector?.('.tutor-chips__chip')
        el?.focus?.()
      })
    },
    applyUiAction(action) {
      if (action.type !== 'navigate') {
        this.materialAction = action
        return
      }
      if (action.view === 'tutor') return
      const route = routeForNavigate(action)
      if (route && this.$router) {
        this.stopSpeaking()
        const sessionId = this.session.id
        setTutorReturn(sessionId)
        const nav = this.$router.push(route)
        // A refused or failed navigation must not leave a "Back to the tutor" button behind.
        Promise.resolve(nav).then((failure) => {
          if (failure) clearTutorReturn()
        }, () => clearTutorReturn())
      }
    },
    async runTool(name, args, learnerText) {
      const run = () => this.guard(async () => {
        this.stopSpeaking() // a new user turn interrupts what is being read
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
        this.stopSpeaking() // barge-in: a self-assessment is a user turn too
        const response = await selfAssess(this.session.id, verdict)
        this.result = response.result
        this.applyState(response.state)
        await this.refreshSuggestions()
      }, run)
      await run()
    },
    async sendMessage(message) {
      if (this.busy) {
        this.queuedMessages = [...this.queuedMessages, message]
        return
      }
      const run = () => this.guard(async () => {
        const history = this.transcript
          .filter((e) => e.role === 'learner' || e.role === 'tutor')
          .slice(-8)
          .map((e) => ({ role: e.role, text: e.text.slice(0, 300) }))
        this.stopSpeaking() // barge-in: a new user turn interrupts what is being read
        this.addEntry('learner', message)
        const response = await sendTurn(this.session.id, { callId: newCallId(), message, history })
        // Added before the routed tool runs, so a reply and a card it brings arrive in one update.
        this.addEntry('tutor', response.reply.text, { speakable: true })
        if (response.routed_tool) {
          // A hint's text is also the reply; do not show it twice.
          await this.applyTool(response.routed_tool.name, response.routed_tool.result, response.state, { echoHint: false })
        }
        this.applyState(response.state)
        if (response.reply.reason === 'rate_limit' || response.reply.reason === 'fallback') {
          this.notice = t('learning', 'AI daily limit reached – cards continue without explanations.')
        }
      }, run)
      await run()
    },
    async finish() {
      const run = () => this.guard(async () => {
        this.stopSpeaking()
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
/* Wide screens: the card and the conversation sit side by side; below 900px one column. */
.tutor-view__stage { display: grid; grid-template-columns: minmax(0, 1fr); gap: 16px; align-items: start; }
@media (min-width: 900px) {
  .tutor-view--wide { max-width: 1200px; }
  .tutor-view__stage--split { grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); }
  .tutor-view__stage .tutor-view__side { position: sticky; top: 16px; max-height: 70vh; overflow-y: auto; }
}
.tutor-view__side { display: flex; flex-direction: column; gap: 12px; min-width: 0; }
/* empty: stays mounted (the log is a live region) but takes no room and is not seen */
.tutor-view__stage .tutor-view__side--empty { position: absolute; width: 1px; height: 1px; max-height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
.tutor-view__title { margin: 0; }
.tutor-view__ai-note { margin: -8px 0 0; font-size: 0.9em; color: var(--color-text-maxcontrast); }
.tutor-view__profile-link { margin: -8px 0 0; font-size: 0.9em; }
.tutor-view__link { background: none !important; border: 0; min-height: 0; padding: 0; color: var(--color-primary-element); text-decoration: underline; cursor: pointer; }
.tutor-view__quiet { color: var(--color-text-maxcontrast); }
.tutor-view__btn { align-self: flex-start; }
.tutor-view__notice { padding: 8px 12px; border-radius: var(--border-radius-large); background: var(--color-background-dark); }
</style>
