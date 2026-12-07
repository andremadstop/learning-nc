<template>
  <div v-if="hints.length" class="question-review-hints">
    <NcNoteCard v-for="h in hints" :key="h.question_id" type="warning">
      <p class="question-review-hints__title" dir="auto">
        {{ t('learning', 'Check this question: {question}', { question: h.question_text }, undefined, { escape: false }) }}
      </p>
      <p dir="auto">
        {{ t('learning', 'At least {share}% of {answers}+ answers chose: {option}', { share: h.option_share, answers: h.answers, option: h.option_text }, undefined, { escape: false }) }}
      </p>
      <p v-if="Array.isArray(h.concepts) && h.concepts.length" dir="auto">
        {{ t('learning', 'Frequent misconception: {concepts}', { concepts: h.concepts.join(', ') }, undefined, { escape: false }) }}
      </p>
    </NcNoteCard>
  </div>
</template>

<script>
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { t } from '@nextcloud/l10n'
import { getQuestionHints } from '../services/TutorProfileService.js'

/**
 * S20: wrong options that at least half of the answers chose, aggregated by the server over
 * enough students. Renders nothing for an empty list or an error: a hint is an extra, never a gap.
 */
export default {
  name: 'QuestionReviewHints',
  components: { NcNoteCard },
  props: {
    courseId: { type: Number, required: true },
  },
  data() {
    return { hints: [] }
  },
  watch: {
    courseId() { this.load() },
  },
  mounted() {
    this.load()
  },
  methods: {
    t,
    async load() {
      try {
        const data = await getQuestionHints(this.courseId)
        this.hints = Array.isArray(data?.hints) ? data.hints : []
      } catch (e) {
        this.hints = []
      }
    },
  },
}
</script>

<style scoped>
.question-review-hints { display: flex; flex-direction: column; gap: 8px; margin-bottom: 12px; }
.question-review-hints p { margin: 0; overflow-wrap: anywhere; }
.question-review-hints__title { font-weight: 600; }
</style>
