<template>
  <form class="tutor-composer" @submit.prevent="send">
    <label class="tutor-composer__label" :for="inputId">{{ t('learning', 'Ask the tutor or answer here') }}</label>
    <div class="tutor-composer__row">
      <textarea
        :id="inputId"
        v-model="text"
        dir="auto"
        rows="2"
        maxlength="1000"
        :disabled="disabled"
        @keydown.enter.exact.prevent="send" />
      <button type="submit" class="tutor-btn tutor-btn--primary" :disabled="disabled || !trimmed">
        {{ t('learning', 'Send') }}
      </button>
    </div>
  </form>
</template>

<script>
import { t } from '@nextcloud/l10n'

let composerCounter = 0

/** Free text to the dialogue turn; the server decides whether it is an answer, a hint request or a question. */
export default {
  name: 'TutorComposer',
  props: {
    disabled: { type: Boolean, default: false },
  },
  emits: ['send'],
  data() {
    composerCounter += 1
    return { text: '', inputId: 'tutor-composer-' + composerCounter }
  },
  computed: {
    trimmed() {
      return this.text.trim()
    },
  },
  methods: {
    t,
    send() {
      if (this.disabled || !this.trimmed) {
        return
      }
      this.$emit('send', this.trimmed)
      this.text = ''
    },
  },
}
</script>

<style scoped>
.tutor-composer__label { display: block; margin-bottom: 4px; color: var(--color-text-maxcontrast); }
.tutor-composer__row { display: flex; gap: 8px; align-items: flex-end; }
.tutor-composer__row textarea { flex: 1; min-width: 0; }
.tutor-btn {
  min-height: 44px; padding: 6px 16px; border-radius: var(--border-radius-element, 8px);
  border: 1px solid var(--color-border-maxcontrast); background: var(--color-main-background);
  color: var(--color-main-text); cursor: pointer;
}
.tutor-btn--primary { background: var(--color-primary-element); color: var(--color-primary-element-text); border-color: transparent; }
.tutor-btn.tutor-btn--primary:hover, .tutor-btn.tutor-btn--primary:focus { background: var(--color-primary-element-hover); color: var(--color-primary-element-text); }
.tutor-btn:disabled { opacity: 0.5; cursor: not-allowed; }
</style>
