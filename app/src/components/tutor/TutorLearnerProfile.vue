<template>
  <div v-if="visible" class="tutor-profile">
    <p class="section-desc">
      {{ t('learning', 'These are the teaching preferences and misunderstandings the AI tutor has stored about you. You decide what stays.') }}
    </p>
    <p class="tutor-profile__info">{{ t('learning', 'Course leads never see this.') }}</p>
    <p class="tutor-profile__info">{{ t('learning', 'Your mastery is calculated from your answers and is not stored here.') }}</p>
    <p class="tutor-profile__info">
      {{ t('learning', 'Your exam goal and date live in your Learning Profile') }}
      <button type="button" class="tutor-profile__link" @click="openLearningProfile">
        {{ t('learning', 'Open Learning Profile') }}
      </button>
    </p>

    <NcNoteCard v-if="error" type="error">{{ error }}</NcNoteCard>

    <h4>{{ t('learning', 'Applied') }}</h4>
    <p v-if="applied.length === 0" class="tutor-profile__quiet">{{ t('learning', 'Nothing is applied yet.') }}</p>
    <ul v-else class="tutor-profile__list">
      <li v-for="p in applied" :key="p.id" class="tutor-profile__row" :data-pref-id="p.id">
        <div class="tutor-profile__text">
          <strong>{{ keyLabel(p.key) }}</strong>: <span class="tutor-profile__value" dir="auto">{{ valueLabel(p.key, p.value) }}</span>
          <span class="tutor-profile__meta">{{ scopeLabel(p) }} · {{ sourceLabel(p) }}</span>
        </div>
        <div v-if="editId === p.id" class="tutor-profile__edit">
          <NcSelect
            v-if="isEnum(p.key)"
            class="tutor-profile__select"
            :input-id="'tutor-profile-edit-' + p.id"
            :model-value="optionFor(p.key, editValue)"
            :options="valueOptions(p.key)"
            :clearable="false"
            label-outside
            @update:model-value="(o) => editValue = o.value" />
          <input
            v-else
            v-model="editValue"
            class="tutor-profile__input"
            type="text"
            maxlength="120"
            :aria-label="t('learning', 'Value')">
          <NcButton variant="primary" :disabled="busy || !editValue" @click="saveEdit(p)">{{ t('learning', 'Save') }}</NcButton>
          <NcButton variant="tertiary" @click="editId = null">{{ t('learning', 'Cancel') }}</NcButton>
        </div>
        <div v-else class="tutor-profile__actions">
          <NcButton variant="secondary" :disabled="busy" @click="startEdit(p)">{{ t('learning', 'Change') }}</NcButton>
          <NcButton v-if="p.source === 'tutor'" variant="secondary" :disabled="busy" @click="act(() => reject(p.id))">
            {{ t('learning', 'Reject') }}
          </NcButton>
          <NcButton variant="tertiary" :disabled="busy" @click="act(() => remove(p.id))">{{ t('learning', 'Delete') }}</NcButton>
        </div>
      </li>
    </ul>

    <template v-if="suggested.length">
      <h4>{{ t('learning', 'Suggestions') }}</h4>
      <p class="tutor-profile__quiet">{{ t('learning', 'The tutor noticed this. It applies only after you confirm it.') }}</p>
      <ul class="tutor-profile__list">
        <li v-for="p in suggested" :key="p.id" class="tutor-profile__row" :data-pref-id="p.id">
          <div class="tutor-profile__text">
            <strong>{{ keyLabel(p.key) }}</strong>: <span class="tutor-profile__value" dir="auto">{{ valueLabel(p.key, p.value) }}</span>
            <span class="tutor-profile__meta">{{ scopeLabel(p) }}</span>
            <blockquote v-for="(e, i) in evidenceOf(p)" :key="i" class="tutor-profile__evidence" dir="auto">{{ e.text }}</blockquote>
          </div>
          <div class="tutor-profile__actions">
            <NcButton variant="primary" :disabled="busy" @click="act(() => confirm(p.id))">{{ t('learning', 'Confirm') }}</NcButton>
            <NcButton variant="secondary" :disabled="busy" @click="act(() => reject(p.id))">{{ t('learning', 'Reject') }}</NcButton>
            <NcButton variant="tertiary" :disabled="busy" @click="act(() => remove(p.id))">{{ t('learning', 'Delete') }}</NcButton>
          </div>
        </li>
      </ul>
    </template>

    <template v-if="rejected.length">
      <h4>{{ t('learning', 'Will not be suggested again') }}</h4>
      <ul class="tutor-profile__list">
        <li v-for="p in rejected" :key="p.id" class="tutor-profile__row" :data-pref-id="p.id">
          <div class="tutor-profile__text">
            <strong>{{ keyLabel(p.key) }}</strong>: <span class="tutor-profile__value" dir="auto">{{ valueLabel(p.key, p.value) }}</span>
            <span class="tutor-profile__meta">{{ scopeLabel(p) }}</span>
          </div>
          <div class="tutor-profile__actions">
            <NcButton variant="tertiary" :disabled="busy" @click="act(() => remove(p.id))">{{ t('learning', 'Remove') }}</NcButton>
          </div>
        </li>
      </ul>
    </template>

    <template v-if="misconceptions.length">
      <h4>{{ t('learning', 'Observed misunderstandings') }}</h4>
      <ul class="tutor-profile__list">
        <li v-for="m in misconceptions" :key="m.id" class="tutor-profile__row" :data-miscon-id="m.id">
          <div class="tutor-profile__text">
            <strong dir="auto">{{ m.concept }}</strong>
            <span class="tutor-profile__meta">{{ n('learning', 'seen %n time', 'seen %n times', m.seen_count) }} · {{ lastSeen(m) }}</span>
            <span v-if="m.note" class="tutor-profile__note" dir="auto">{{ m.note }}</span>
          </div>
          <div class="tutor-profile__actions">
            <NcButton variant="tertiary" :disabled="busy" @click="act(() => removeMisconception(m.id))">{{ t('learning', 'Delete') }}</NcButton>
          </div>
        </li>
      </ul>
    </template>

    <details class="tutor-profile__adddetails">
    <summary class="tutor-profile__addsummary">{{ t('learning', 'Add preference') }}</summary>
    <div class="tutor-profile__add">
      <label for="tutor-profile-add-key">{{ t('learning', 'Preference') }}</label>
      <NcSelect
        input-id="tutor-profile-add-key"
        class="tutor-profile__select"
        :model-value="keyOptions.find((o) => o.value === addKey)"
        :options="keyOptions"
        :clearable="false"
        label-outside
        @update:model-value="onAddKey" />
      <label v-if="isEnum(addKey)" for="tutor-profile-add-value">{{ t('learning', 'Value') }}</label>
      <NcSelect
        v-if="isEnum(addKey)"
        input-id="tutor-profile-add-value"
        class="tutor-profile__select"
        :model-value="optionFor(addKey, addValue)"
        :options="valueOptions(addKey)"
        :clearable="false"
        label-outside
        @update:model-value="(o) => addValue = o.value" />
      <template v-else>
        <label for="tutor-profile-add-text">{{ t('learning', 'Value') }}</label>
        <input id="tutor-profile-add-text" v-model="addValue" class="tutor-profile__input" type="text" maxlength="120">
      </template>
      <label for="tutor-profile-add-course">{{ t('learning', 'Applies to') }}</label>
      <NcSelect
        input-id="tutor-profile-add-course"
        class="tutor-profile__select"
        :model-value="courseOptions.find((o) => o.value === addCourse)"
        :options="courseOptions"
        :clearable="false"
        label-outside
        @update:model-value="(o) => addCourse = o.value" />
      <NcButton variant="primary" :disabled="busy || !addValue" @click="saveNew">{{ t('learning', 'Add') }}</NcButton>
    </div>
    </details>

    <div class="tutor-profile__danger">
      <NcButton v-if="!confirmAll" variant="error" :disabled="busy" @click="confirmAll = true">
        {{ t('learning', 'Delete everything the tutor knows about me') }}
      </NcButton>
      <div v-else class="tutor-profile__confirm" role="alertdialog" aria-labelledby="tutor-profile-confirm-text">
        <p id="tutor-profile-confirm-text">
          {{ t('learning', 'This deletes all stored preferences, suggestions and observed misunderstandings. It cannot be undone.') }}
        </p>
        <NcButton variant="error" :disabled="busy" @click="doDeleteAll">{{ t('learning', 'Yes, delete everything') }}</NcButton>
        <NcButton variant="tertiary" @click="confirmAll = false">{{ t('learning', 'Cancel') }}</NcButton>
      </div>
    </div>
  </div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { n, t } from '@nextcloud/l10n'
import {
  getProfile, setPreference, confirmPreference, rejectPreference, deletePreference,
  deleteMisconception, deleteAll,
} from '../../services/TutorProfileService.js'
import { getState, tutorErrorInfo } from '../../services/TutorService.js'
import { LEARNING_PROFILE_SECTION } from '../../utils/telosProfile.js'

const KEYS = ['explain_style', 'pace', 'brevity', 'language', 'goal_hint']

export default {
  name: 'TutorLearnerProfile',
  components: { NcButton, NcNoteCard, NcSelect },
  emits: ['visible'],
  data() {
    return {
      loaded: false,
      state: null,
      preferences: [],
      misconceptions: [],
      values: {},
      error: '',
      busy: false,
      editId: null,
      editValue: '',
      addKey: 'explain_style',
      addValue: '',
      addCourse: 0,
      confirmAll: false,
    }
  },
  computed: {
    applied() { return this.preferences.filter((p) => p.status === 'applied') },
    suggested() { return this.preferences.filter((p) => p.status === 'suggested') },
    rejected() { return this.preferences.filter((p) => p.status === 'rejected') },
    /** Like #70: nothing to show when the tutor is unavailable and nothing is stored. */
    visible() {
      if (!this.loaded) return false
      const tutorUsable = !!this.state && (this.state.available === true || this.state.reason === 'consent_required')
      return tutorUsable || this.preferences.length > 0 || this.misconceptions.length > 0
    },
    keyOptions() {
      return KEYS.map((value) => ({ value, label: this.keyLabel(value) }))
    },
    courseOptions() {
      const courses = Array.isArray(this.state?.courses) ? this.state.courses : []
      return [
        { value: 0, label: t('learning', 'All courses') },
        ...courses.map((c) => ({ value: c.id, label: String(c.name) })),
      ]
    },
  },
  watch: {
    visible: {
      immediate: true,
      handler(v) { this.$emit('visible', v) },
    },
  },
  async mounted() {
    // the state decides whether the tutor is offered; the profile is read either way
    const [state, profile] = await Promise.allSettled([getState(), getProfile()])
    if (state.status === 'fulfilled') this.state = state.value
    if (profile.status === 'fulfilled') this.applyProfile(profile.value)
    else this.error = t('learning', 'The profile could not be loaded.')
    this.loaded = true
  },
  methods: {
    t,
    n,
    applyProfile(data) {
      this.preferences = Array.isArray(data?.preferences) ? data.preferences : []
      this.misconceptions = Array.isArray(data?.misconceptions) ? data.misconceptions : []
      this.values = data?.values && typeof data.values === 'object' ? data.values : {}
      if (!this.addValue) this.addValue = this.firstValue(this.addKey)
    },
    async reload() {
      this.applyProfile(await getProfile())
    },
    isEnum(key) { return key !== 'goal_hint' },
    firstValue(key) { return this.isEnum(key) ? (this.values[key]?.[0] ?? '') : '' },
    keyLabel(key) {
      switch (key) {
      case 'explain_style': return t('learning', 'Explanation style')
      case 'pace': return t('learning', 'Pace')
      case 'brevity': return t('learning', 'Answer length')
      case 'language': return t('learning', 'Wording')
      case 'goal_hint': return t('learning', 'Goal note')
      default: return String(key)
      }
    },
    valueLabel(key, value) {
      const labels = {
        analogy: t('learning', 'With analogies'),
        example: t('learning', 'With examples'),
        steps: t('learning', 'In steps'),
        slow: t('learning', 'Slow'),
        normal: t('learning', 'Normal'),
        fast: t('learning', 'Fast'),
        short: t('learning', 'Short'),
        detailed: t('learning', 'Detailed'),
        plain: t('learning', 'Plain words'),
        technical: t('learning', 'Technical terms'),
      }
      return this.isEnum(key) && Object.prototype.hasOwnProperty.call(labels, value) ? labels[value] : String(value)
    },
    valueOptions(key) {
      return (this.values[key] || []).map((value) => ({ value, label: this.valueLabel(key, value) }))
    },
    optionFor(key, value) {
      return this.valueOptions(key).find((o) => o.value === value) ?? null
    },
    scopeLabel(p) {
      if (!p.course_id) return t('learning', 'All courses')
      return p.course_name ? String(p.course_name) : t('learning', 'One course')
    },
    evidenceOf(p) { return Array.isArray(p.evidence) ? p.evidence : [] },
    sourceLabel(p) {
      if (p.source === 'tutor') return t('learning', 'Applied after 3 sessions')
      return this.evidenceOf(p).length ? t('learning', 'Confirmed by you') : t('learning', 'Set by you')
    },
    lastSeen(m) {
      if (!m.last_seen) return ''
      const seen = Number(m.last_seen)
      // a Unix timestamp in seconds, or a date string the server already formatted
      return Number.isFinite(seen) && seen > 0 ? new Date(seen * 1000).toLocaleDateString() : String(m.last_seen)
    },
    onAddKey(option) {
      this.addKey = option.value
      this.addValue = this.firstValue(option.value)
    },
    startEdit(p) {
      this.editId = p.id
      this.editValue = p.value
    },
    fail(e) {
      const { status, error } = tutorErrorInfo(e)
      this.error = status === 422 || error === 'value_not_allowed'
        ? t('learning', 'Please leave out health or personal traits.')
        : t('learning', 'That did not work. Please try again.')
    },
    /** Runs one profile call, then reloads the list; every failure shows one message. */
    async act(call) {
      this.busy = true
      this.error = ''
      try {
        await call()
        this.editId = null
        await this.reload()
      } catch (e) {
        this.fail(e)
      } finally {
        this.busy = false
      }
    },
    // thin wrappers: a template cannot reach the imported service functions
    confirm: confirmPreference,
    reject: rejectPreference,
    remove: deletePreference,
    removeMisconception: deleteMisconception,
    saveEdit(p) {
      return this.act(() => setPreference({ key: p.key, value: this.editValue, courseId: p.course_id || 0 }))
    },
    async saveNew() {
      await this.act(() => setPreference({ key: this.addKey, value: this.addValue, courseId: this.addCourse }))
      if (!this.error) this.addValue = this.firstValue(this.addKey)
    },
    async doDeleteAll() {
      await this.act(() => deleteAll())
      if (!this.error) this.confirmAll = false
    },
    openLearningProfile() {
      this.$router?.push({ name: 'settings', query: { section: LEARNING_PROFILE_SECTION } })
    },
  },
}
</script>

<style scoped>
.tutor-profile { display: flex; flex-direction: column; gap: 8px; min-width: 0; }
.tutor-profile h4 { margin: 12px 0 0; }
.tutor-profile__info, .tutor-profile__quiet, .tutor-profile__meta { margin: 0; color: var(--color-text-maxcontrast); }
.tutor-profile__meta { display: block; font-size: 0.9em; }
.tutor-profile__list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px; }
.tutor-profile__row { display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: center; justify-content: space-between; padding: 8px 12px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large); }
.tutor-profile__text { flex: 1 1 14rem; min-width: 0; overflow-wrap: anywhere; }
.tutor-profile__actions, .tutor-profile__edit { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.tutor-profile__evidence { margin: 4px 0 0; padding-inline-start: 8px; border-inline-start: 3px solid var(--color-border-dark); color: var(--color-text-maxcontrast); }
.tutor-profile__note { display: block; }
.tutor-profile__add { display: flex; flex-direction: column; gap: 6px; max-width: 24rem; }
.tutor-profile__select { width: 100%; }
.tutor-profile__input { width: 100%; }
.tutor-profile__addsummary { cursor: pointer; font-weight: 600; margin-top: 12px; }
.tutor-profile__add { margin-top: 8px; }
.tutor-profile__link { background: none !important; min-height: 0; border: 0; padding: 0; color: var(--color-primary-element); text-decoration: underline; cursor: pointer; }
.tutor-profile__danger { margin-top: 16px; }
.tutor-profile__confirm { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
</style>
