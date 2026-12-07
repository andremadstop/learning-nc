<template>
  <section ref="panel" class="tutor-panel" role="region" :aria-label="title" @keydown.esc.stop="$emit('close')">
    <div class="tutor-panel__head">
      <h3 ref="heading" class="tutor-panel__title" tabindex="-1" dir="auto">{{ title }}</h3>
      <span class="tutor-panel__badge">{{ originLabel(target.origin) }}</span>
      <NcButton type="button" variant="tertiary" class="tutor-panel__close" @click="$emit('close')">
        {{ t('learning', 'Close') }}
      </NcButton>
    </div>

    <template v-if="action.type === 'open_document'">
      <p v-if="target.chapter" class="tutor-panel__chapter" dir="auto">{{ target.chapter }}</p>
      <blockquote v-if="target.excerpt" class="tutor-panel__excerpt" dir="auto">{{ target.excerpt }}</blockquote>
      <template v-if="target.url">
        <NcButton v-if="target.file_type === 'markdown'" type="button" variant="secondary" @click="reading = true">
          {{ t('learning', 'Open document') }}
        </NcButton>
        <a v-else-if="target.file_type === 'pdf'" :href="target.url" target="_blank" rel="noopener noreferrer">
          {{ t('learning', 'Open PDF') }}
        </a>
      </template>
      <MaterialReader
        v-if="reading && target.url"
        :url="target.url"
        :file-name="title"
        @close="reading = false" />
    </template>

    <img
      v-else-if="action.type === 'show_image'"
      class="tutor-panel__image"
      :src="target.url"
      :alt="target.alt"
      loading="lazy">

    <template v-else-if="action.type === 'play_video'">
      <VideoPlayer
        v-if="target.player === 'nc-files'"
        :content-id="target.content_id"
        :duration-seconds="target.duration_seconds || 0"
        :title="title" />
      <VideoConsentOverlay
        v-else-if="target.player === 'vimeo' || target.player === 'youtube-nocookie'"
        :source-type="target.player"
        :embed-id="target.embed_id"
        :content-id="target.content_id"
        :title="title"
        :duration-seconds="target.duration_seconds || 0" />
      <audio v-else-if="target.player === 'audio'" controls preload="none" :src="target.url" />
    </template>
  </section>
</template>

<script>
import { defineAsyncComponent } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import { originLabel } from '../../utils/tutorUiAction.js'

/**
 * Shows one server-delivered, already normalized ui_action (never navigate). The excerpt is text,
 * never HTML; every URL was checked by normalizeUiAction.
 */
export default {
  name: 'TutorMaterialPanel',
  components: {
    NcButton,
    MaterialReader: defineAsyncComponent(() => import('../MaterialReader.vue')),
    VideoPlayer: defineAsyncComponent(() => import('../VideoPlayer.vue')),
    VideoConsentOverlay: defineAsyncComponent(() => import('../VideoConsentOverlay.vue')),
  },
  props: {
    action: { type: Object, required: true },
  },
  emits: ['close'],
  data() {
    return { reading: false }
  },
  computed: {
    target() {
      return this.action.target
    },
    title() {
      return this.target.title || this.action.label
    },
  },
  watch: {
    action() {
      this.reading = false
      this.$nextTick(() => this.$refs.heading?.focus())
    },
  },
  mounted() {
    this.$refs.heading?.focus()
  },
  methods: { t, originLabel },
}
</script>

<style scoped>
.tutor-panel { display: flex; flex-direction: column; gap: 8px; padding: 12px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large); }
.tutor-panel__head { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.tutor-panel__title { margin: 0; flex: 1 1 auto; font-size: 1.05em; }
.tutor-panel__badge { padding: 0 6px; border-radius: var(--border-radius-pill); background: var(--color-background-dark); color: var(--color-text-maxcontrast); font-size: 0.8em; }
.tutor-panel__chapter { margin: 0; color: var(--color-text-maxcontrast); }
.tutor-panel__excerpt { margin: 0; padding-inline-start: 12px; border-inline-start: 3px solid var(--color-border-dark); white-space: pre-wrap; }
.tutor-panel__image { max-width: 100%; height: auto; }
</style>
