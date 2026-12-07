<template>
  <section class="tutor-start" :aria-label="t('learning', 'Start a tutor session')">
    <template v-if="goal">
      <p class="tutor-start__goal" dir="auto">
        {{ t('learning', 'Goal: {cards} in about {minutes}.', {
          cards: n('learning', '%n card', '%n cards', goal.target_cards ?? 0),
          minutes: n('learning', '%n minute', '%n minutes', goal.minutes ?? 20) }) }}
        <span v-if="goal.weak_objectives && goal.weak_objectives.length">
          {{ t('learning', 'Focus areas: {areas}', { areas: goal.weak_objectives.join(', ') }) }}
        </span>
      </p>
    </template>
    <template v-if="!compact">
      <p v-if="openSession" class="tutor-start__resume">
        {{ t('learning', 'You have an unfinished session.') }}
        <button type="button" class="tutor-btn" :disabled="busy" @click="$emit('resume', openSession.id)">
          {{ t('learning', 'Continue') }}
        </button>
      </p>
      <div v-if="courses.length > 1" class="tutor-start__field">
        <label :for="courseId">{{ t('learning', 'Course') }}</label>
        <select :id="courseId" v-model="selectedCourse">
          <option v-for="c in courses" :key="c.id" :value="c.id" dir="auto">{{ c.name }}</option>
        </select>
      </div>
      <fieldset class="tutor-start__field">
        <legend>{{ t('learning', 'Mode') }}</legend>
        <label><input v-model="mode" type="radio" value="walk"> {{ t('learning', 'Walk through what is due') }}</label>
        <label><input v-model="mode" type="radio" value="focus"> {{ t('learning', 'Focus on one topic') }}</label>
      </fieldset>
      <div v-if="mode === 'focus'" class="tutor-start__field">
        <label :for="focusId">{{ t('learning', 'Topic') }}</label>
        <select v-if="weakObjectives.length" :id="focusId" v-model="focusKey">
          <option v-for="key in weakObjectives" :key="key" :value="key" dir="auto">{{ key }}</option>
        </select>
        <input v-else :id="focusId" v-model="focusKey" type="text" dir="auto" maxlength="64">
      </div>
      <button type="button" class="tutor-btn tutor-btn--primary" :disabled="!canStart" @click="start">
        {{ t('learning', 'Start') }}
      </button>
    </template>
  </section>
</template>

<script>
import { n, t } from '@nextcloud/l10n'

/**
 * Choose course and mode and start. With `goal` (the server's goal of a running session) it shows
 * the target; with `compact` it shows only that. The focus topic comes from the weak objectives
 * the server reported for an earlier or open session, else it is typed.
 */
export default {
  name: 'TutorSessionStart',
  props: {
    courses: { type: Array, default: () => [] },
    openSession: { type: Object, default: null },
    goal: { type: Object, default: null },
    weakObjectives: { type: Array, default: () => [] },
    compact: { type: Boolean, default: false },
    busy: { type: Boolean, default: false },
  },
  emits: ['start', 'resume'],
  data() {
    return {
      mode: 'walk',
      selectedCourse: this.courses.length ? this.courses[0].id : null,
      focusKey: '',
      courseId: 'tutor-course',
      focusId: 'tutor-focus',
    }
  },
  computed: {
    canStart() {
      return !this.busy && this.selectedCourse !== null && (this.mode === 'walk' || this.focusKey.trim() !== '')
    },
  },
  watch: {
    courses(list) {
      if (!list.some((c) => c.id === this.selectedCourse)) {
        this.selectedCourse = list.length ? list[0].id : null
      }
    },
  },
  methods: {
    t,
    n,
    start() {
      if (!this.canStart) {
        return
      }
      const payload = { courseId: this.selectedCourse, mode: this.mode }
      if (this.mode === 'focus') {
        payload.focusKey = this.focusKey.trim()
      }
      this.$emit('start', payload)
    },
  },
}
</script>

<style scoped>
.tutor-start__field { display: flex; flex-direction: column; gap: 4px; margin: 12px 0; border: 0; padding: 0; }
.tutor-start__field label { display: flex; gap: 8px; align-items: center; min-height: 44px; }
.tutor-btn {
  min-height: 44px; padding: 6px 16px; border-radius: var(--border-radius-element, 8px);
  border: 1px solid var(--color-border-maxcontrast); background: var(--color-main-background);
  color: var(--color-main-text); cursor: pointer;
}
.tutor-btn--primary { background: var(--color-primary-element); color: var(--color-primary-element-text); border-color: transparent; }
.tutor-btn.tutor-btn--primary:hover, .tutor-btn.tutor-btn--primary:focus { background: var(--color-primary-element-hover); color: var(--color-primary-element-text); }
.tutor-btn:disabled { opacity: 0.5; cursor: not-allowed; }
</style>
