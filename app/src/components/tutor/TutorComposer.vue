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
    <div v-if="voice.stt_enabled || voice.tts_enabled" class="tutor-composer__voice">
      <TutorPushToTalk
        v-if="voice.stt_enabled"
        :lang="voice.voice_lang || ''"
        :speaker="speaker"
        :thinking="busy"
        :speaking="speaking"
        @final="sendVoice" />
      <p v-else-if="speaking" class="tutor-composer__status" role="status">{{ t('learning', 'Speaking …') }}</p>
      <button v-if="speaking" type="button" class="tutor-btn" @click="$emit('stop')">
        {{ t('learning', 'Stop') }}
      </button>
    </div>
  </form>
</template>

<script>
import { t } from '@nextcloud/l10n'
import TutorPushToTalk from './TutorPushToTalk.vue'

let composerCounter = 0

/** Free text to the dialogue turn; the server decides whether it is an answer, a hint request or a question. */
export default {
  name: 'TutorComposer',
  components: { TutorPushToTalk },
  props: {
    disabled: { type: Boolean, default: false },
    // {tts_enabled, stt_enabled, voice_lang} from the tutor state
    voice: { type: Object, default: () => ({}) },
    speaker: { type: Object, default: null },
    busy: { type: Boolean, default: false },
    speaking: { type: Boolean, default: false },
  },
  emits: ['send', 'stop'],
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
    // Spoken text goes out at once; the talk button is never locked, the view queues it while a request runs.
    sendVoice(text) {
      const value = String(text || '').trim()
      if (value) {
        this.$emit('send', value)
      }
    },
  },
}
</script>

<style scoped>
.tutor-composer__label { display: block; margin-bottom: 4px; color: var(--color-text-maxcontrast); }
.tutor-composer__row { display: flex; gap: 8px; align-items: flex-end; }
.tutor-composer__voice { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-start; margin-top: 8px; }
.tutor-composer__status { margin: 0; color: var(--color-text-maxcontrast); }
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
