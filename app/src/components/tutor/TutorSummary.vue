<template>
  <section class="tutor-summary" :aria-label="t('learning', 'Session summary')">
    <h3>{{ t('learning', 'Session summary') }}</h3>
    <ul class="tutor-summary__facts">
      <li>{{ t('learning', 'Cards: {count}', { count: summary.cards ?? 0 }) }}</li>
      <li>{{ t('learning', 'Right on the first try: {count}', { count: summary.first_try ?? 0 }) }}</li>
      <li v-if="summary.sure_total > 0">
        {{ t('learning', 'You were sure {total} times and right {correct} times ({percent} %).', {
          total: summary.sure_total, correct: summary.sure_correct, percent: calibrationPercent }) }}
      </li>
      <li v-if="summary.new_misconceptions > 0">
        {{ t('learning', 'New misconceptions to watch: {count}', { count: summary.new_misconceptions }) }}
      </li>
      <li v-if="summary.resolved_misconceptions > 0">
        {{ t('learning', 'Misconceptions cleared: {count}', { count: summary.resolved_misconceptions }) }}
      </li>
      <li>{{ t('learning', 'Due tomorrow: {count}', { count: summary.due_tomorrow ?? 0 }) }}</li>
    </ul>
    <ul v-if="masteryRows.length" class="tutor-summary__mastery">
      <li v-for="row in masteryRows" :key="row.key" dir="auto">
        {{ row.key }}: {{ row.before }} → {{ row.after }}
      </li>
    </ul>
    <button type="button" class="tutor-btn tutor-btn--primary" @click="$emit('restart')">
      {{ t('learning', 'Start a new session') }}
    </button>
  </section>
</template>

<script>
import { t } from '@nextcloud/l10n'

const percentOf = (m) => {
  const value = typeof m === 'number' ? m : (m && m.known !== false ? m.value : null)
  return typeof value === 'number' ? Math.round(value * 100) + ' %' : '–'
}

/** The balance of a closed session, as the server computed it. */
export default {
  name: 'TutorSummary',
  props: {
    summary: { type: Object, required: true },
  },
  emits: ['restart'],
  computed: {
    calibrationPercent() {
      return Math.round((this.summary.calibration ?? 0) * 100)
    },
    masteryRows() {
      return Object.entries(this.summary.mastery || {}).map(([key, m]) => ({
        key, before: percentOf(m?.before), after: percentOf(m?.after),
      }))
    },
  },
  methods: { t },
}
</script>

<style scoped>
.tutor-summary__facts, .tutor-summary__mastery { padding-inline-start: 20px; margin: 8px 0 16px; }
.tutor-btn {
  min-height: 44px; padding: 6px 16px; border-radius: var(--border-radius-element, 8px);
  border: 1px solid var(--color-border-maxcontrast); background: var(--color-main-background);
  color: var(--color-main-text); cursor: pointer;
}
.tutor-btn--primary { background: var(--color-primary-element); color: var(--color-primary-element-text); border-color: transparent; }
.tutor-btn.tutor-btn--primary:hover, .tutor-btn.tutor-btn--primary:focus { background: var(--color-primary-element-hover); color: var(--color-primary-element-text); }
</style>
