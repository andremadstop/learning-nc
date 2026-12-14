<template>
	<section class="notice-assignment" data-test="notice-assignment">
		<h4 class="notice-assignment__title">
			{{ t('learning', 'Zuweisung') }}
		</h4>
		<p class="notice-assignment__help">
			{{ published
				? t('learning', 'Neu Zugewiesene sehen den Aushang sofort. Ihre Frist beginnt heute.')
				: t('learning', 'Zugewiesene sehen den Aushang erst nach dem Veröffentlichen. Ihre Frist beginnt dann.') }}
		</p>

		<div class="notice-assignment__row">
			<NcSelect
				v-model="selected"
				class="notice-assignment__select"
				:input-label="t('learning', 'Personen')"
				:placeholder="t('learning', 'Name suchen …')"
				:options="options"
				:multiple="true"
				:filterable="false"
				:loading="searching"
				:close-on-select="false"
				:disabled="busy"
				label="label"
				data-test="notice-assign-select"
				@search="onSearch" />
			<NcButton
				variant="primary"
				data-test="notice-assign-add"
				:disabled="selected.length === 0 || busy"
				@click="add">
				{{ busy ? t('learning', 'Wird zugewiesen …') : t('learning', 'Zuweisen') }}
			</NcButton>
		</div>

		<p v-if="error" class="notice-assignment__error" role="alert" data-test="notice-assign-error">
			{{ error }}
		</p>
		<p v-if="resultText" class="notice-assignment__result" role="status" data-test="notice-assign-result">
			{{ resultText }}
		</p>

		<p v-if="loadFailed" class="notice-assignment__error" role="alert" data-test="notice-assignees-load-error">
			{{ t('learning', 'Die Zuweisungen konnten nicht geladen werden.') }}
			<NcButton variant="tertiary" @click="load">
				{{ t('learning', 'Erneut versuchen') }}
			</NcButton>
		</p>
		<template v-else-if="loaded">
			<p v-if="active.length === 0" class="notice-assignment__empty" data-test="notice-assignees-empty">
				{{ t('learning', 'Noch niemand zugewiesen.') }}
			</p>
			<ul v-else class="notice-assignment__list" data-test="notice-assignees">
				<li v-for="person in active" :key="person.member_ref" class="notice-assignment__person" :data-test="'notice-assignee-' + person.member_ref">
					<span class="notice-assignment__name"><bdi>{{ person.display_name }}</bdi></span>
					<span class="notice-assignment__since">{{ t('learning', 'seit {date}', { date: formatDate(person.assigned_at) }) }}</span>
					<NcButton
						v-if="person.via && person.via.direct"
						variant="tertiary"
						:aria-label="t('learning', '{name} entfernen', { name: person.display_name })"
						:disabled="busy"
						:data-test="'notice-assignee-remove-' + person.member_ref"
						@click="remove(person)">
						{{ t('learning', 'Entfernen') }}
					</NcButton>
				</li>
			</ul>
			<details v-if="left.length > 0" class="notice-assignment__left" data-test="notice-assignees-left">
				<summary>{{ t('learning', 'Ausgeschieden ({n})', { n: left.length }) }}</summary>
				<ul class="notice-assignment__list">
					<li v-for="person in left" :key="person.member_ref" class="notice-assignment__person">
						<span class="notice-assignment__name"><bdi>{{ person.display_name }}</bdi></span>
						<span class="notice-assignment__since">{{ t('learning', 'ausgeschieden am {date}', { date: formatDate(person.left_at) }) }}</span>
					</li>
				</ul>
			</details>
		</template>
	</section>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { toOptions } from '../utils/member-picker.js'
import { formatNoticeDate } from '../utils/noticeView.js'
import { noticeErrorText } from '../utils/noticeErrors.js'
import { addNoticeAssignees, fetchNoticeAssignees, removeNoticeAssignee } from '../services/noticeApi.js'

const SEARCH_DEBOUNCE_MS = 250

/**
 * Course type "notice": who has to read and confirm it. Instructors pick people (the course's
 * member search, so the instance's sharing rules apply) and assign them directly; a person can
 * be removed again. Who left stays listed below (their confirmations stay as evidence).
 * Emits `changed` after every change, so the report next to it reloads.
 */
export default {
	name: 'NoticeAssignment',

	components: { NcButton, NcSelect },

	props: {
		courseId: {
			type: Number,
			required: true,
		},
	},

	emits: ['changed'],

	data() {
		return {
			assignees: [],
			published: false,
			// the notice timezone the dates are shown in ('' = the reader's own)
			timezone: '',
			loaded: false,
			loadFailed: false,
			selected: [],
			options: [],
			searching: false,
			searchTimer: null,
			searchSeq: 0,
			busy: false,
			error: '',
			resultText: '',
		}
	},

	computed: {
		active() {
			return this.assignees.filter((person) => !person.left_at)
		},
		left() {
			return this.assignees.filter((person) => person.left_at)
		},
	},

	mounted() {
		this.load()
	},

	beforeUnmount() {
		clearTimeout(this.searchTimer)
	},

	methods: {
		t,

		// in the notice's timezone, like the report below
		formatDate(seconds) {
			return formatNoticeDate(seconds, this.timezone)
		},

		apply(data) {
			this.assignees = Array.isArray(data?.assignees) ? data.assignees : []
			this.published = data?.published === true
			this.timezone = typeof data?.timezone === 'string' ? data.timezone : ''
			this.loaded = true
		},

		async load() {
			this.loadFailed = false
			try {
				this.apply(await fetchNoticeAssignees(this.courseId))
			} catch (e) {
				this.loadFailed = true
			}
		},

		onSearch(term) {
			const search = (term || '').trim()
			clearTimeout(this.searchTimer)
			if (!search) {
				this.options = []
				this.searching = false
				return
			}
			this.searching = true
			this.searchTimer = setTimeout(() => this.runSearch(search), SEARCH_DEBOUNCE_MS)
		},

		async runSearch(term) {
			const seq = ++this.searchSeq
			try {
				const url = generateUrl('/apps/learning/api/courses/{courseId}/member-search', { courseId: this.courseId })
				const { data } = await axios.get(url, { params: { search: term } })
				if (seq !== this.searchSeq) return
				// people only: groups follow in a later step
				this.options = toOptions(data).filter((option) => option.type === 'user')
			} catch (e) {
				if (seq !== this.searchSeq) return
				this.options = []
				this.error = t('learning', 'Die Suche ist fehlgeschlagen.')
			} finally {
				if (seq === this.searchSeq) this.searching = false
			}
		},

		async add() {
			this.busy = true
			this.error = ''
			this.resultText = ''
			try {
				const data = await addNoticeAssignees(this.courseId, this.selected.map((option) => option.value))
				this.apply(data.assignees)
				this.resultText = this.describe(data.result || {})
				this.selected = []
				this.$emit('changed')
			} catch (e) {
				this.error = noticeErrorText(e)
			} finally {
				this.busy = false
			}
		},

		describe(result) {
			const parts = []
			const added = (result.added || []).length
			const already = (result.already || []).length
			const instructors = (result.instructors || []).length
			const notFound = (result.not_found || []).length
			if (added) parts.push(t('learning', 'Zugewiesen: {n}', { n: added }))
			if (already) parts.push(t('learning', 'Schon zugewiesen: {n}', { n: already }))
			if (instructors) parts.push(t('learning', 'Lehrkräfte des Aushangs werden nicht zugewiesen: {n}', { n: instructors }))
			if (notFound) parts.push(t('learning', 'Nicht gefunden: {names}', { names: result.not_found.join(', ') }))
			return parts.join(' · ')
		},

		async remove(person) {
			this.busy = true
			this.error = ''
			this.resultText = ''
			try {
				this.apply(await removeNoticeAssignee(this.courseId, person.member_ref))
				this.$emit('changed')
			} catch (e) {
				this.error = noticeErrorText(e)
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.notice-assignment {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin-block-end: 24px;
}

.notice-assignment__title {
	margin: 0;
}

.notice-assignment__help,
.notice-assignment__since,
.notice-assignment__empty {
	color: var(--color-text-maxcontrast);
	margin: 0;
}

.notice-assignment__row {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 8px;
}

.notice-assignment__select {
	flex: 1 1 280px;
	min-width: 0;
}

.notice-assignment__error {
	color: var(--color-error-text);
	margin: 0;
}

.notice-assignment__result {
	margin: 0;
}

.notice-assignment__list {
	list-style: none;
	margin: 0;
	padding: 0;
}

.notice-assignment__person {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 4px 12px;
	padding-block: 6px;
	border-block-end: 1px solid var(--color-border);
}

.notice-assignment__name {
	font-weight: 600;
}
</style>
