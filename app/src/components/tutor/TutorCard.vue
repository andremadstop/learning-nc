<template>
  <article class="tutor-card" :aria-label="t('learning', 'Tutor card')">
    <div v-if="progress && progress.target_cards > 0" class="tutor-card__progress-row">
      <div
        class="tutor-card__progress"
        role="progressbar"
        aria-valuemin="0"
        :aria-valuemax="progress.target_cards"
        :aria-valuenow="Math.min(progress.cards, progress.target_cards)"
        :aria-label="t('learning', 'Progress')">
        <div class="tutor-card__progress-bar" :style="{ width: progressPercent + '%' }" />
      </div>
      <span class="tutor-card__count">{{ t('learning', '{done} of {total}', { done: Math.min(progress.cards, progress.target_cards), total: progress.target_cards }) }}</span>
    </div>
    <p v-if="card.scenario" class="tutor-card__scenario" dir="auto">{{ card.scenario }}</p>
    <p class="tutor-card__question" dir="auto">{{ card.question || card.text }}</p>

    <!-- recall: the question without options -->
    <form v-if="phase === 'recall' || phase === 'open_input'" class="tutor-card__free" @submit.prevent="submitFree">
      <label :for="freeId">
        {{ phase === 'recall' ? t('learning', 'Answer in your own words') : t('learning', 'Your answer') }}
      </label>
      <textarea :id="freeId" v-model="freeText" dir="auto" rows="3" maxlength="1000" :disabled="busy" />
      <NcButton type="submit" :disabled="busy || !freeText.trim()" variant="primary">
        {{ t('learning', 'Submit') }}
      </NcButton>
    </form>

    <!-- awaiting_answer and after the check: the options -->
    <div v-if="options.length" class="tutor-card__options" role="group" :aria-label="t('learning', 'Answer options')">
      <button
        v-for="option in options"
        :key="option.key"
        type="button"
        class="tutor-card__option"
        :class="optionClass(option)"
        :aria-pressed="phase === 'awaiting_answer' ? (isSelected(option) ? 'true' : 'false') : null"
        :disabled="phase !== 'awaiting_answer' || busy || isEliminated(option)"
        @click="toggle(option)">
        <span class="tutor-card__key">{{ option.key }}</span>
        <span dir="auto">{{ option.text }}</span>
        <span v-if="isEliminated(option)" class="tutor-card__badge">{{ t('learning', 'ruled out') }}</span>
        <span v-else-if="phase === 'checked' && option.is_correct === true && !rich" class="tutor-card__badge">
          {{ t('learning', 'Correct answer') }}
        </span>
        <span v-else-if="phase === 'checked' && option.is_correct === true" class="tutor-card__badge">
          <span aria-hidden="true">&#10003;</span>
          <span class="tutor-card__sr">{{ t('learning', 'Correct answer') }}</span>
        </span>
        <span v-else-if="isWrongChoice(option)" class="tutor-card__badge">
          {{ t('learning', 'Your choice') }}
        </span>
      </button>
    </div>

    <div v-if="phase === 'awaiting_answer'" class="tutor-card__confidence" role="radiogroup" :aria-label="t('learning', 'How sure are you?')">
      <span class="tutor-card__confidence-label">{{ t('learning', 'How sure are you?') }}</span>
      <NcButton
        v-for="level in confidenceLevels"
        :key="level.value"
        type="button"
        role="radio"
        variant="secondary"
        :class="{ 'tutor-card__level--selected': confidence === level.value }"
        :aria-checked="confidence === level.value ? 'true' : 'false'"
        :disabled="busy"
        @click="confidence = level.value">
        {{ level.label }}
      </NcButton>
    </div>
    <div v-if="phase === 'recall' || phase === 'awaiting_answer'" class="tutor-card__actions">
      <NcButton
        v-if="phase === 'awaiting_answer'"
        type="button"
        :disabled="busy || selectedKeys.length === 0 || confidence === ''"
        @click="submitChoice" variant="primary">
        {{ t('learning', 'Check answer') }}
      </NcButton>
      <NcButton
        type="button"
        :disabled="busy || hintsLeft <= 0"
        @click="$emit('hint')" variant="secondary">
        {{ t('learning', 'Hint ({count} left)', { count: hintsLeft }) }}
      </NcButton>
    </div>

    <!-- needs_review: model answer and self-assessment -->
    <section v-if="phase === 'needs_review'" class="tutor-card__review">
      <p v-if="card.model_answer" dir="auto"><strong>{{ t('learning', 'Model answer') }}:</strong> {{ card.model_answer }}</p>
      <p>{{ t('learning', 'Compare your answer with the model answer. How well did you recall it?') }}</p>
      <div class="tutor-card__assess">
        <NcButton type="button" :disabled="busy" @click="$emit('self-assess', 'had_it')" variant="secondary">{{ t('learning', 'I had it') }}</NcButton>
        <NcButton type="button" :disabled="busy" @click="$emit('self-assess', 'partly')" variant="secondary">{{ t('learning', 'Partly') }}</NcButton>
        <NcButton type="button" :disabled="busy" @click="$emit('self-assess', 'missed')" variant="secondary">{{ t('learning', 'Missed it') }}</NcButton>
      </div>
    </section>

    <!-- checked: the solution is unlocked -->
    <section v-if="phase === 'checked'" class="tutor-card__result">
      <p v-if="verdictText" class="tutor-card__verdict" :class="result.correct ? 'tutor-card__verdict--right' : 'tutor-card__verdict--wrong'" role="status">{{ verdictText }}</p>
      <p v-if="card.model_answer" dir="auto"><strong>{{ t('learning', 'Model answer') }}:</strong> {{ card.model_answer }}</p>
      <p v-if="result && result.practice_only" class="tutor-card__note">{{ t('learning', 'Practice only: this answer does not change your schedule.') }}</p>
      <p v-if="nextReviewDays !== null" class="tutor-card__note">
        {{ n('learning', 'Next review in %n day.', 'Next review in %n days.', nextReviewDays) }}
      </p>
      <p v-if="gamification && typeof xp === 'number' && xp > 0" class="tutor-card__note">{{ t('learning', '+{xp} XP', { xp }) }}</p>
      <RichFeedbackPanel v-if="rich" :rich="rich" :answers="options" :selected-ids="selectedIds" />
      <p v-if="card.explanation && !rich" class="tutor-card__explanation" dir="auto">{{ card.explanation }}</p>
      <div class="tutor-card__next">
        <NcButton type="button" :disabled="busy" @click="$emit('next')" variant="primary">
          {{ t('learning', 'Next card') }}
        </NcButton>
      </div>
    </section>
  </article>
</template>

<script>
import { n, t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import RichFeedbackPanel from '../RichFeedbackPanel.vue'

let cardCounter = 0

/**
 * One tutor card in the phase the server reports. It renders only what the API returned: options
 * appear when the server sends them, correctness and feedback only after the server unlocked
 * them. Choosing "sure" or "unsure" is mandatory before a choice can be submitted.
 */
export default {
  name: 'TutorCard',
  components: { NcButton, RichFeedbackPanel },
  props: {
    card: { type: Object, required: true },
    // recall | awaiting_answer | open_input | needs_review | checked
    phase: { type: String, required: true },
    hintsLeft: { type: Number, default: 0 },
    progress: { type: Object, default: null },
    busy: { type: Boolean, default: false },
    gamification: { type: Boolean, default: false },
    // result of check_answer / self-assess for this card
    result: { type: Object, default: null },
    eliminated: { type: Array, default: () => [] },
  },
  emits: ['submit-free', 'submit-choice', 'hint', 'self-assess', 'next'],
  data() {
    cardCounter += 1
    return { freeText: '', selectedKeys: [], confidence: '', freeId: 'tutor-free-' + cardCounter }
  },
  computed: {
    options() {
      return Array.isArray(this.card.options) ? this.card.options : []
    },
    multi() {
      return this.card.type === 'multi'
    },
    confidenceLevels() {
      return [
        { value: 'sure', label: t('learning', 'Sure') },
        { value: 'unsure', label: t('learning', 'Unsure') },
      ]
    },
    progressPercent() {
      const target = this.progress?.target_cards || 0
      return target > 0 ? Math.min(100, Math.round((this.progress.cards / target) * 100)) : 0
    },
    rich() {
      if (!Array.isArray(this.card.option_feedback) && !this.card.key_takeaway) {
        return null
      }
      return { option_feedback: this.card.option_feedback || [], key_takeaway: this.card.key_takeaway || '' }
    },
    chosenKeys() {
      return Array.isArray(this.result?.chosen) ? this.result.chosen : []
    },
    selectedIds() {
      return this.options.filter((o) => this.chosenKeys.includes(o.key)).map((o) => o.id)
    },
    verdictText() {
      if (!this.result || typeof this.result.correct !== 'boolean') {
        return ''
      }
      return this.result.correct ? t('learning', 'Correct.') : t('learning', 'Not quite.')
    },
    nextReviewDays() {
      const days = this.result?.next_review_days
      return typeof days === 'number' ? days : null
    },
    xp() {
      return this.result?.xp
    },
  },
  watch: {
    // A new card starts clean: no selection, no carried-over confidence.
    'card.questionId'() {
      this.reset()
    },
    phase(next, previous) {
      if (previous === 'recall' && next === 'awaiting_answer') {
        this.freeText = ''
      }
    },
  },
  methods: {
    t,
    n,
    reset() {
      this.freeText = ''
      this.selectedKeys = []
      this.confidence = ''
    },
    isSelected(option) {
      return this.selectedKeys.includes(option.key)
    },
    isEliminated(option) {
      return this.eliminated.includes(option.key)
    },
    isWrongChoice(option) {
      return this.phase === 'checked' && option.is_correct !== true && this.chosenKeys.includes(option.key)
    },
    optionClass(option) {
      return {
        'tutor-card__option--selected': this.isSelected(option) || this.chosenKeys.includes(option.key),
        'tutor-card__option--correct': this.phase === 'checked' && option.is_correct === true,
        'tutor-card__option--eliminated': this.isEliminated(option),
        'tutor-card__option--wrong': this.isWrongChoice(option),
      }
    },
    toggle(option) {
      if (this.phase !== 'awaiting_answer' || this.isEliminated(option)) {
        return
      }
      if (this.multi) {
        this.selectedKeys = this.isSelected(option)
          ? this.selectedKeys.filter((k) => k !== option.key)
          : [...this.selectedKeys, option.key].sort()
      } else {
        this.selectedKeys = [option.key]
      }
    },
    submitFree() {
      const answer = this.freeText.trim()
      if (this.busy || !answer) {
        return
      }
      this.$emit('submit-free', answer)
    },
    submitChoice() {
      if (this.busy || this.selectedKeys.length === 0 || this.confidence === '') {
        return
      }
      this.$emit('submit-choice', { answer: this.selectedKeys.join(', '), confidence: this.confidence })
    },
  },
}
</script>

<style scoped>
.tutor-card { display: flex; flex-direction: column; gap: 12px; align-items: flex-start; }
.tutor-card__progress-row { display: flex; align-items: center; gap: 8px; width: 100%; }
.tutor-card__count { font-size: 0.9em; color: var(--color-text-maxcontrast); white-space: nowrap; }
.tutor-card__progress { flex: 1; min-width: 0; height: 8px; border-radius: 4px; background: var(--color-background-dark); overflow: hidden; }
.tutor-card__progress-bar { height: 100%; background: var(--color-primary-element); }
.tutor-card__scenario { color: var(--color-text-maxcontrast); }
.tutor-card__question { font-weight: 600; }
.tutor-card__free { display: flex; flex-direction: column; gap: 8px; width: 100%; align-items: flex-start; }
.tutor-card__free textarea { width: 100%; }
.tutor-card__options { display: flex; flex-direction: column; gap: 8px; width: 100%; }
.tutor-card__option {
  display: flex; gap: 10px; align-items: center; text-align: start; min-height: 44px; padding: 8px 12px;
  border: 1px solid var(--color-border-maxcontrast); border-radius: var(--border-radius-large);
  background: var(--color-main-background); color: var(--color-main-text); cursor: pointer;
}
.tutor-card__option--selected { border-color: var(--color-primary-element); box-shadow: 0 0 0 2px var(--color-primary-element); }
.tutor-card__option--correct { border-color: var(--color-success); }
/* After the check every option is disabled; the browser fade must not wash out the verdict. */
.tutor-card__option:disabled.tutor-card__option--correct { opacity: 1; border-width: 2px; color: var(--color-main-text); }
.tutor-card__option:disabled.tutor-card__option--wrong { opacity: 1; border-color: var(--color-error); color: var(--color-main-text); box-shadow: none; }
.tutor-card__level--selected { box-shadow: inset 0 0 0 2px var(--color-primary-element); font-weight: 600; }
.tutor-card__actions { display: flex; flex-wrap: wrap; gap: 8px; }
.tutor-card__next { position: sticky; bottom: 0; padding: 8px 0; background: var(--color-main-background); }
.tutor-card__verdict--right { color: var(--color-success-text, var(--color-success)); }
.tutor-card__verdict--wrong { color: var(--color-error-text, var(--color-error)); }
.tutor-card__option--eliminated { opacity: 0.55; text-decoration: line-through; }
.tutor-card__option:disabled { cursor: default; }
.tutor-card__key { font-weight: 700; min-width: 1.5em; }
.tutor-card__sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
.tutor-card__badge { margin-inline-start: auto; font-size: 0.85em; color: var(--color-text-maxcontrast); text-decoration: none; }
.tutor-card__confidence { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.tutor-card__assess { display: flex; gap: 8px; flex-wrap: wrap; }
.tutor-card__result, .tutor-card__review { display: flex; flex-direction: column; gap: 8px; width: 100%; align-items: flex-start; }
.tutor-card__verdict { font-weight: 600; }
.tutor-card__explanation { white-space: pre-line; }
.tutor-card__result { min-width: 0; }
.tutor-card__result :deep(.rich-feedback) { width: 100%; }
/* Scannable feedback (visual order only; the DOM/reading order stays as in the shared RichFeedbackPanel, a documented exception): the correct option first, wrong ones compact below it (the list is a flex column). */
.tutor-card__result :deep(.rich-feedback__option--correct) { order: -1; }
.tutor-card__result :deep(.rich-feedback__option--wrong) { padding: 6px 12px; font-size: 0.95em; }
.tutor-card__result :deep(.rich-feedback__option--wrong .rich-feedback__text) { margin-top: 2px; }
.tutor-card__note { color: var(--color-text-maxcontrast); }
</style>
