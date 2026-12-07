<template>
  <section v-if="items.length" class="tutor-chips" :aria-label="t('learning', 'Material for this card')">
    <h3 class="tutor-chips__title">{{ t('learning', 'Material for this card') }}</h3>
    <ul class="tutor-chips__list">
      <li v-for="item in items" :key="item.ref">
        <NcButton
          type="button"
          variant="tertiary"
          class="tutor-chips__chip"
          :disabled="busy"
          :data-ref="item.ref"
          :aria-label="`${item.title} (${originLabel(item.origin)})`"
          @click="$emit('open', item.ref)">
          <span class="tutor-chips__icon" aria-hidden="true">{{ icon(item.kind) }}</span>
          <span class="tutor-chips__label" dir="auto">{{ item.title }}</span>
          <span class="tutor-chips__badge">{{ originLabel(item.origin) }}</span>
        </NcButton>
      </li>
    </ul>
  </section>
</template>

<script>
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import { originLabel } from '../../utils/tutorUiAction.js'

const ICONS = { document: '\u{1F4C4}', image: '\u{1F5BC}', audio: '\u{1F50A}', video: '\u{25B6}', tip: '\u{1F4A1}' }

/** Server-suggested material for the current card. A click only hands the opaque ref back. */
export default {
  name: 'TutorMaterialChips',
  components: { NcButton },
  props: {
    items: { type: Array, default: () => [] },
    busy: { type: Boolean, default: false },
  },
  emits: ['open'],
  methods: {
    t,
    originLabel,
    icon: (kind) => ICONS[kind] || '',
  },
}
</script>

<style scoped>
.tutor-chips__title { margin: 0 0 4px; font-size: 1em; }
.tutor-chips__list { display: flex; flex-wrap: wrap; gap: 4px; margin: 0; padding: 0; list-style: none; }
.tutor-chips__badge {
  margin-inline-start: 6px; padding: 0 6px; border-radius: var(--border-radius-pill);
  background: var(--color-background-dark); color: var(--color-text-maxcontrast); font-size: 0.8em;
}
.tutor-chips__icon { margin-inline-end: 4px; }
</style>
