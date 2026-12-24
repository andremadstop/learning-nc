<template>
	<section class="notice-assignment" data-test="notice-assignment">
		<h4 class="notice-assignment__title">
			{{ t('learning', 'Zuweisung') }}
		</h4>
		<p class="notice-assignment__help">
			{{ published
				? t('learning', 'Neu Zugewiesene sehen den Aushang sofort. Ihre Frist beginnt heute.')
				: t('learning', 'Zugewiesene sehen den Aushang erst nach dem Veröffentlichen. Ihre Frist beginnt dann.') }}
			{{ t('learning', 'Gruppen werden laufend abgeglichen: Wer dazukommt, wird zugewiesen; wer die Gruppe verlässt, scheidet aus.') }}
		</p>

		<p v-if="syncError === 'group_too_large'"
			class="notice-assignment__banner"
			role="alert"
			data-test="notice-sync-error">
			{{ t('learning', 'Eine zugewiesene Gruppe hat mehr als {max} Mitglieder. Der Abgleich ist angehalten, bis die Gruppe kleiner ist oder nicht mehr zugewiesen wird.', { max: maxGroupMembers }) }}
		</p>

		<p v-if="pendingAccess > 0"
			class="notice-assignment__banner"
			role="status"
			data-test="notice-pending-access">
			{{ t('learning', 'Zugewiesen, aber noch ohne Zugang: {n}. Jeder Abgleich versucht es erneut, die Frist beginnt erst mit dem Zugang.', { n: pendingAccess }) }}
		</p>

		<div class="notice-assignment__row">
			<NcSelect
				v-model="selected"
				class="notice-assignment__select"
				:input-label="t('learning', 'Personen oder Gruppen')"
				:placeholder="t('learning', 'Name oder Gruppe suchen …')"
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

		<div v-if="loaded && !loadFailed" class="notice-assignment__groups">
			<ul v-if="groups.length > 0" class="notice-assignment__chips" data-test="notice-groups">
				<li v-for="group in groups"
					:key="group.group_id"
					class="notice-assignment__chip"
					:class="{ 'notice-assignment__chip--missing': !group.available }"
					:data-test="'notice-group-' + group.group_id">
					<span class="notice-assignment__chip-name"><bdi>{{ group.display_name }}</bdi></span>
					<span v-if="group.unlink_pending" class="notice-assignment__chip-count" :data-test="'notice-group-pending-' + group.group_id">
						{{ t('learning', 'wird gelöst, sobald der Abgleich wieder läuft') }}
					</span>
					<span v-else-if="group.available && group.member_count !== null" class="notice-assignment__chip-count">
						{{ t('learning', '{n} Mitglieder', { n: group.member_count }) }}
					</span>
					<span v-else-if="!group.available" class="notice-assignment__chip-count">
						{{ group.missing_since
							? t('learning', 'nicht erreichbar seit {date}', { date: formatDate(group.missing_since) })
							: t('learning', 'nicht erreichbar') }}
					</span>
					<NcButton v-if="!group.unlink_pending"
						variant="tertiary"
						:aria-label="t('learning', 'Gruppe {name} nicht mehr zuweisen', { name: group.display_name })"
						:disabled="busy"
						:data-test="'notice-group-unlink-' + group.group_id"
						@click="unlink(group)">
						{{ t('learning', 'Lösen') }}
					</NcButton>
				</li>
			</ul>
			<div class="notice-assignment__sync">
				<NcButton variant="secondary"
					:disabled="busy"
					data-test="notice-sync-now"
					@click="syncNow">
					{{ t('learning', 'Jetzt abgleichen') }}
				</NcButton>
				<span class="notice-assignment__hint">
					{{ t('learning', 'Sonst geschieht das alle 15 Minuten. Änderungen aus einem Verzeichnisdienst gelten ab dem Abgleich, der sie findet.') }}
				</span>
			</div>
		</div>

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
					<span v-if="viaGroups(person).length > 0" class="notice-assignment__via" :data-test="'notice-assignee-via-' + person.member_ref">
						{{ person.via.direct
							? t('learning', 'direkt und über Gruppe {groups}', { groups: viaGroups(person).join(', ') })
							: t('learning', 'über Gruppe {groups}', { groups: viaGroups(person).join(', ') }) }}
					</span>
					<span v-if="person.access_pending" class="notice-assignment__via" :data-test="'notice-assignee-pending-' + person.member_ref">
						{{ t('learning', 'noch ohne Zugang') }}
					</span>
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
						<span v-if="leftReason(person)" class="notice-assignment__via">{{ leftReason(person) }}</span>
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
import { buildBulkPayload, toOptions } from '../utils/member-picker.js'
import { formatNoticeDate, noticeGroupNames, noticeLeftReasonLabel } from '../utils/noticeView.js'
import { noticeErrorText } from '../utils/noticeErrors.js'
import { addNoticeAssignees, fetchNoticeAssignees, removeNoticeAssignee, syncNotice, unlinkNoticeGroup } from '../services/noticeApi.js'

const SEARCH_DEBOUNCE_MS = 250

/**
 * Course type "notice": who has to read and confirm it. Instructors pick people and groups (the
 * course's member search, so the instance's sharing rules apply). People are assigned directly
 * and can be removed again; a group is followed continuously (who joins is assigned, who leaves
 * leaves) until it is unlinked. Someone assigned only through a group has no remove button, the
 * list names the group instead. A group too large for the sync stops it visibly (banner).
 * Who left stays listed below with the reason (their confirmations stay as evidence).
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
			groups: [],
			syncError: null,
			maxGroupMembers: 5000,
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
		// assigned to the published notice, but setting up the access failed
		pendingAccess() {
			return this.active.filter((person) => person.access_pending === true).length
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

		viaGroups(person) {
			return noticeGroupNames(person?.via?.groups, this.groups)
		},

		leftReason(person) {
			return noticeLeftReasonLabel(person?.left_reason ?? null)
		},

		apply(data) {
			this.assignees = Array.isArray(data?.assignees) ? data.assignees : []
			this.groups = Array.isArray(data?.groups) ? data.groups : []
			this.syncError = typeof data?.sync_error === 'string' ? data.sync_error : null
			this.maxGroupMembers = Number.isInteger(data?.max_group_members) ? data.max_group_members : 5000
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
				this.options = toOptions(data).map((option) => option.type === 'group'
					? { ...option, label: t('learning', 'Gruppe: {name}', { name: option.label }) }
					: option)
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
				const { userIds, groupIds } = buildBulkPayload(this.selected, 'student')
				const data = await addNoticeAssignees(this.courseId, userIds, groupIds)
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
			const linked = (result.groups_linked || []).map((g) => g.display_name || g.group_id)
			const alreadyLinked = (result.groups_already || []).length
			const unavailable = result.groups_unavailable || []
			if (linked.length) parts.push(t('learning', 'Gruppe zugewiesen: {names}', { names: linked.join(', ') }))
			if (result.group_members_added) parts.push(t('learning', 'Über Gruppen zugewiesen: {n}', { n: result.group_members_added }))
			if (alreadyLinked) parts.push(t('learning', 'Gruppe schon zugewiesen: {n}', { n: alreadyLinked }))
			if (unavailable.length) parts.push(t('learning', 'Gruppe nicht verfügbar: {names}', { names: unavailable.join(', ') }))
			return parts.join(' · ')
		},

		async unlink(group) {
			if (!window.confirm(t('learning', 'Gruppe {name} nicht mehr zuweisen? Ihre Mitglieder scheiden aus, außer sie sind direkt oder über eine andere Gruppe zugewiesen. Ihre Bestätigungen bleiben erhalten.', { name: group.display_name }))) {
				return
			}
			this.busy = true
			this.error = ''
			this.resultText = ''
			try {
				this.apply(await unlinkNoticeGroup(this.courseId, group.group_id))
				this.$emit('changed')
			} catch (e) {
				this.error = noticeErrorText(e)
			} finally {
				this.busy = false
			}
		},

		async syncNow() {
			this.busy = true
			this.error = ''
			this.resultText = ''
			try {
				const data = await syncNotice(this.courseId)
				this.apply(data.assignees)
				const result = data.result || {}
				this.resultText = t('learning', 'Abgeglichen: {opened} neu zugewiesen, {closed} ausgeschieden, {versions} geänderte Dokumente.', {
					opened: result.opened ?? 0, closed: result.closed ?? 0, versions: result.versions ?? 0,
				})
				this.$emit('changed')
			} catch (e) {
				this.error = noticeErrorText(e)
			} finally {
				this.busy = false
			}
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
.notice-assignment__banner {
	margin: 0;
	padding: 8px 12px;
	border-inline-start: 4px solid var(--color-warning);
	background: var(--color-warning-hover, var(--color-background-dark));
	border-radius: var(--border-radius);
}

.notice-assignment__groups {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.notice-assignment__chips {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	list-style: none;
	margin: 0;
	padding: 0;
}

.notice-assignment__chip {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	padding-inline: 12px 4px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-pill, 999px);
}

.notice-assignment__chip--missing {
	border-style: dashed;
}

.notice-assignment__chip-name {
	font-weight: 600;
}

.notice-assignment__chip-count,
.notice-assignment__hint,
.notice-assignment__via {
	color: var(--color-text-maxcontrast);
}

.notice-assignment__sync {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}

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
