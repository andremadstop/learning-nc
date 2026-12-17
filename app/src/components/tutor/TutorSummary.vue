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
      <li v-if="summary.due_tomorrow !== null && summary.due_tomorrow !== undefined">
        {{ t('learning', 'Due tomorrow: {count}', { count: summary.due_tomorrow }) }}
      </li>
    </ul>
    <ul v-if="masteryRows.length" class="tutor-summary__mastery">
      <li v-for="row in masteryRows" :key="row.key" dir="auto">
        {{ row.key }}: {{ row.before }} → {{ row.after }}
      </li>
    </ul>
    <NcButton type="button" @click="$emit('restart')" variant="primary">
      {{ t('learning', 'Start a new session') }}
    </NcButton>
  </section>
</template>

<script>
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'

const percentOf = (m) => {
  const value = typeof m === 'number' ? m : (m && m.known !== false ? m.value : null)
  return typeof value === 'number' ? Math.round(value * 100) + ' %' : '–'
}

/** The balance of a closed session, as the server computed it. */
export default {
  name: 'TutorSummary',
  components: { NcButton },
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
</style>
