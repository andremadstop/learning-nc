<template>
  <div
    ref="log"
    class="tutor-transcript"
    role="log"
    aria-live="polite"
    :aria-label="t('learning', 'Conversation with the tutor')">
    <p
      v-for="entry in visibleEntries"
      :key="entry.id"
      dir="auto"
      class="tutor-transcript__entry"
      :class="'tutor-transcript__entry--' + entry.role">
      <span class="tutor-transcript__who">{{ whoLabel(entry.role) }}</span>
      {{ entry.text }}
    </p>
  </div>
</template>

<script>
import { t } from '@nextcloud/l10n'

export const TRANSCRIPT_MAX_ENTRIES = 40

/**
 * The dialogue of one session as a polite live region. Only the last 40 entries are kept in the
 * DOM, so a long session does not grow the page or the screen-reader log.
 */
export default {
  name: 'TutorTranscript',
  props: {
    // [{id, role: 'learner'|'tutor'|'system', text}]
    entries: { type: Array, default: () => [] },
  },
  computed: {
    visibleEntries() {
      return this.entries.slice(-TRANSCRIPT_MAX_ENTRIES)
    },
    lastId() {
      const last = this.entries[this.entries.length - 1]
      return last ? last.id : null
    },
  },
  watch: {
    lastId() {
      this.$nextTick(() => {
        const el = this.$refs.log
        if (el) {
          el.scrollTop = el.scrollHeight
        }
      })
    },
  },
  methods: {
    t,
    whoLabel(role) {
      if (role === 'learner') return t('learning', 'You')
      if (role === 'tutor') return t('learning', 'AI tutor')
      return ''
    },
  },
}
</script>

<style scoped>
.tutor-transcript {
  max-height: 14rem;
  overflow-y: auto;
  padding: 8px 12px;
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius-large);
  background: var(--color-main-background);
}
.tutor-transcript:empty { display: none; }
.tutor-transcript__entry { margin: 6px 0; }
.tutor-transcript__who { font-weight: 600; margin-inline-end: 6px; }
.tutor-transcript__entry--system { color: var(--color-text-maxcontrast); font-style: italic; }
</style>
