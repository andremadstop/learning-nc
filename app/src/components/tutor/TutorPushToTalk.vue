<template>
  <div class="tutor-ptt">
    <p v-if="!supported" class="tutor-ptt__note" role="status">
      {{ t('learning', 'Speaking is not available in this browser. You can type instead.') }}
    </p>
    <template v-else>
      <button
        type="button"
        class="tutor-btn tutor-ptt__button"
        :class="{ 'tutor-ptt__button--active': pressed, 'tutor-ptt__button--pulse': pressed && motionOk }"
        :aria-pressed="pressed ? 'true' : 'false'"
        :aria-describedby="hintId"
        @pointerdown.prevent="begin"
        @pointerup="end"
        @pointercancel="end"
        @pointerleave="end"
        @keydown="onKeydown"
        @keyup="onKeyup"
        @blur="end"
        @click.prevent>
        {{ t('learning', 'Hold to talk') }}
      </button>
      <span :id="hintId" class="tutor-ptt__sr">{{ t('learning', 'Hold this button (or hold Space or Enter), speak, then let go.') }}</span>
      <p class="tutor-ptt__status" role="status">{{ statusText }}</p>
      <details class="tutor-ptt__privacy">
        <summary>{{ t('learning', 'Privacy: speech recognition') }}</summary>
        <p v-if="onDevice" class="tutor-ptt__privacy-note">{{ t('learning', 'Speech recognition runs on this device; the audio does not leave it. The tutor only receives the text.') }}</p>
        <p v-else class="tutor-ptt__privacy-note">{{ t('learning', 'Speech recognition runs in your browser. Chrome sends the audio to the browser vendor to turn it into text. The tutor only receives the text.') }}</p>
        <NcButton
          v-if="downloadable"
          type="button"
          variant="secondary"
          class="tutor-ptt__install"
          :disabled="installing"
          @click="install">
          {{ t('learning', 'Download speech recognition for offline use') }}
        </NcButton>
        <p v-if="downloading || installing" class="tutor-ptt__privacy-note" role="status">{{ t('learning', 'Downloading speech recognition …') }}</p>
        <p v-else-if="installFailed" class="tutor-ptt__privacy-note" role="status">{{ t('learning', 'Download failed. Please try again.') }}</p>
      </details>
    </template>
  </div>
</template>

<script>
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import { createRecognizer, getOnDeviceStatus, installOnDevice, isSttSupported } from '../../utils/speech.js'
import { useOptionalA11yStore } from '../../stores/a11yStore.js'

let pttCounter = 0

/**
 * Push-to-talk: hold the button (pointer, Space or Enter), speak, let go. The recognised text is
 * emitted as `final`; an empty result only shows a note and sends nothing. Pressing it also
 * interrupts the tutor's read-aloud (barge-in). It is never disabled by a running request.
 */
export default {
  name: 'TutorPushToTalk',
  components: { NcButton },
  props: {
    lang: { type: String, default: '' },
    // the speaker of the tutor view; cancelled when the learner starts talking
    speaker: { type: Object, default: null },
    thinking: { type: Boolean, default: false },
    speaking: { type: Boolean, default: false },
  },
  emits: ['final'],
  data() {
    pttCounter += 1
    return {
      pressed: false,
      listening: false,
      noCatch: false,
      failed: false,
      onDevice: false,
      downloadable: false,
      installing: false,
      downloading: false,
      installFailed: false,
      supported: isSttSupported(),
      hintId: 'tutor-ptt-hint-' + pttCounter,
      a11y: useOptionalA11yStore(),
    }
  },
  computed: {
    motionOk() {
      const reduced = typeof window !== 'undefined' && typeof window.matchMedia === 'function'
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches
      return !reduced && (!this.a11y || this.a11y.animationsEnabled !== false)
    },
    statusText() {
      if (this.pressed || this.listening) return t('learning', 'Listening …')
      if (this.failed) return t('learning', 'Voice input is currently unavailable.')
      if (this.noCatch) return t('learning', "Didn't catch that.")
      if (this.thinking) return t('learning', 'Thinking …')
      if (this.speaking) return t('learning', 'Speaking …')
      return ''
    },
  },
  watch: {
    lang(next) {
      this.recognizer?.setLang(next)
      this.checkStatus()
    },
  },
  mounted() {
    if (!this.supported) {
      return
    }
    this.gotFinal = false
    this.recognizer = createRecognizer({
      lang: this.lang,
      onModeChange: (value) => {
        this.onDevice = value
      },
      onFinal: (text) => {
        this.gotFinal = true
        if (text) {
          this.$emit('final', text)
        } else {
          this.noCatch = true
        }
      },
      onError: (event) => {
        const code = event?.error
        if (code === 'no-speech' || code === 'aborted') {
          this.noCatch = code === 'no-speech'
        } else {
          this.failed = true
        }
        this.gotFinal = true
        this.pressed = false
        this.listening = false
      },
      onEnd: () => {
        if (this.listening && !this.gotFinal && !this.failed) {
          this.noCatch = true
        }
        this.pressed = false
        this.listening = false
      },
    })
    if (!this.recognizer) {
      this.supported = false
      return
    }
    this.onDevice = this.recognizer.onDevice
    this.checkStatus()
  },
  beforeUnmount() {
    this.speaker?.cancel()
    this.recognizer?.abort()
  },
  methods: {
    t,
    async checkStatus() {
      const recognizer = this.recognizer
      if (!recognizer) {
        return
      }
      const lang = this.lang
      await recognizer.ready
      const status = await getOnDeviceStatus(lang)
      if (recognizer === this.recognizer && lang === this.lang) {
        this.onDevice = recognizer.onDevice
        this.downloadable = status === 'downloadable'
        this.downloading = status === 'downloading'
      }
    },
    // Explicit user action only: downloads the on-device language pack.
    async install() {
      if (this.installing || !this.recognizer) {
        return
      }
      this.installing = true
      this.installFailed = false
      try {
        const ok = await installOnDevice(this.lang)
        if (!ok) {
          this.installFailed = true
        }
        await this.recognizer?.refreshOnDevice()
        await this.checkStatus()
      } catch (e) {
        this.installFailed = true
      } finally {
        this.installing = false
      }
    },
    begin() {
      if (this.pressed || !this.recognizer) {
        return
      }
      this.speaker?.cancel()
      this.noCatch = false
      this.failed = false
      this.gotFinal = false
      this.pressed = true
      try {
        this.recognizer.start()
        this.listening = true
      } catch (e) {
        this.pressed = false
        this.failed = true
      }
    },
    end() {
      if (!this.pressed) {
        return
      }
      this.pressed = false
      try {
        this.recognizer?.stop()
      } catch (e) {
        this.listening = false
      }
    },
    isHoldKey(event) {
      return event.key === ' ' || event.key === 'Spacebar' || event.key === 'Enter'
    },
    onKeydown(event) {
      if (!this.isHoldKey(event)) {
        return
      }
      event.preventDefault()
      if (!event.repeat) {
        this.begin()
      }
    },
    onKeyup(event) {
      if (!this.isHoldKey(event)) {
        return
      }
      event.preventDefault()
      this.end()
    },
  },
}
</script>

<style scoped>
.tutor-ptt { display: flex; flex-direction: column; gap: 6px; align-items: flex-start; }
.tutor-ptt__note { margin: 0; color: var(--color-text-maxcontrast); }
.tutor-ptt__status { margin: 0; min-height: 1.4em; color: var(--color-text-maxcontrast); }
.tutor-ptt__sr {
  position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap;
}
.tutor-ptt__privacy { color: var(--color-text-maxcontrast); max-width: 40rem; }
.tutor-ptt__privacy summary { cursor: pointer; }
.tutor-ptt__button {
  min-height: 44px; padding: 6px 16px; border-radius: var(--border-radius-element, 8px);
  border: 1px solid var(--color-border-maxcontrast); background: var(--color-main-background);
  color: var(--color-main-text); cursor: pointer; touch-action: none; user-select: none;
}
.tutor-ptt__button--active {
  background: var(--color-primary-element); color: var(--color-primary-element-text); border-color: transparent;
}
.tutor-ptt__button.tutor-ptt__button--active:hover, .tutor-ptt__button.tutor-ptt__button--active:focus {
  background: var(--color-primary-element-hover); color: var(--color-primary-element-text);
}
.tutor-ptt__button--pulse { animation: tutor-ptt-pulse 1.2s ease-in-out infinite; }
@keyframes tutor-ptt-pulse {
  0%, 100% { box-shadow: 0 0 0 0 var(--color-primary-element-light, rgba(0, 0, 0, 0.2)); }
  50% { box-shadow: 0 0 0 8px transparent; }
}
@media (prefers-reduced-motion: reduce) {
  .tutor-ptt__button--pulse { animation: none; }
}
</style>
