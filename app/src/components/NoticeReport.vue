<template>
	<section class="notice-report" data-test="notice-report">
		<div class="notice-report__head">
			<h4 class="notice-report__title">
				{{ t('learning', 'Bericht') }}
			</h4>
			<div class="notice-report__filters">
				<label class="notice-report__filter">
					<span>{{ t('learning', 'Status') }}</span>
					<select v-model="status" data-test="notice-report-status" @change="load">
						<option value="">{{ t('learning', 'Alle') }}</option>
						<option v-for="value in filters" :key="value" :value="value">{{ statusLabel(value) }}</option>
					</select>
				</label>
				<label v-if="allDocuments.length > 1" class="notice-report__filter">
					<span>{{ t('learning', 'Dokument') }}</span>
					<select v-model="documentId" data-test="notice-report-document" @change="load">
						<option :value="null">{{ t('learning', 'Alle') }}</option>
						<option v-for="doc in allDocuments" :key="doc.document_id" :value="doc.document_id">{{ doc.title }}</option>
					</select>
				</label>
			</div>
		</div>

		<p v-if="loadFailed" class="notice-report__error" role="alert" data-test="notice-report-error">
			{{ t('learning', 'Der Bericht konnte nicht geladen werden.') }}
			<NcButton variant="tertiary" @click="load">
				{{ t('learning', 'Erneut versuchen') }}
			</NcButton>
		</p>
		<p v-else-if="!report" class="notice-report__muted">
			{{ t('learning', 'Wird geladen …') }}
		</p>
		<template v-else>
			<p v-if="report.sync_error === 'group_too_large'" class="notice-report__warning" role="status" data-test="notice-report-sync-error">
				{{ t('learning', 'Der Gruppenabgleich ist angehalten, weil eine zugewiesene Gruppe zu groß ist. Wer seitdem in eine Gruppe gekommen ist oder sie verlassen hat, fehlt hier noch.') }}
			</p>
			<p v-if="!report.published" class="notice-report__muted" data-test="notice-report-draft">
				{{ t('learning', 'Noch nicht veröffentlicht: Fristen und Status gibt es ab dem Veröffentlichen.') }}
			</p>

			<div v-for="doc in report.documents" :key="doc.document_id" class="notice-report__document" :data-test="'notice-report-document-' + doc.document_id">
				<p class="notice-report__doc-title">
					<strong>{{ doc.title }}</strong>
					<span class="notice-report__muted">{{ t('learning', 'Version {n} vom {date}', { n: doc.version_no, date: formatDate(doc.version_published_at) }) }}</span>
					<span v-if="doc.unavailable" class="notice-report__warning">{{ t('learning', 'Datei gerade nicht lesbar') }}</span>
				</p>
				<div class="notice-report__bar" role="img" :aria-label="countsText(doc.counts)">
					<span
						v-for="part in barParts(doc.counts)"
						:key="part.status"
						class="notice-report__bar-part"
						:class="'notice-report__bar-part--' + part.status"
						:style="{ inlineSize: part.percent + '%' }" />
				</div>
				<p class="notice-report__counts" :data-test="'notice-report-counts-' + doc.document_id">
					{{ countsText(doc.counts) }}
				</p>
			</div>

			<p v-if="report.rows.length === 0" class="notice-report__muted" data-test="notice-report-empty">
				{{ status ? t('learning', 'Niemand mit diesem Status.') : t('learning', 'Noch niemand zugewiesen.') }}
			</p>
			<div v-else class="notice-report__table-wrap">
				<table class="notice-report__table" data-test="notice-report-table">
					<thead>
						<tr>
							<th scope="col">{{ t('learning', 'Person') }}</th>
							<th scope="col">{{ t('learning', 'Zugewiesen seit') }}</th>
							<th scope="col">{{ t('learning', 'Dokument') }}</th>
							<th scope="col">{{ t('learning', 'Fällig am') }}</th>
							<th scope="col">{{ t('learning', 'Status') }}</th>
							<th scope="col">{{ t('learning', 'Bestätigt am') }}</th>
							<th scope="col">{{ t('learning', 'Version') }}</th>
						</tr>
					</thead>
					<tbody>
						<template v-for="row in report.rows" :key="row.member_ref">
							<!-- no document yet (people assigned to a draft before the first upload): the person still shows -->
							<tr
								v-if="row.documents.length === 0"
								:class="{ 'notice-report__row--left': row.left_at }"
								:data-test="'notice-report-row-' + row.member_ref">
								<td>
									<bdi>{{ row.display_name }}</bdi>
									<span v-if="row.left_at" class="notice-report__muted notice-report__left" :data-test="'notice-report-left-' + row.member_ref">
										{{ leftText(row) }}
									</span>
									<span v-if="viaText(row)" class="notice-report__muted notice-report__left" :data-test="'notice-report-via-' + row.member_ref">{{ viaText(row) }}</span>
								</td>
								<td>{{ formatDate(row.assigned_at) }}</td>
								<td colspan="5" class="notice-report__muted">
									{{ t('learning', 'Noch kein Dokument hochgeladen.') }}
								</td>
							</tr>
							<tr
								v-for="(cell, index) in row.documents"
								:key="row.member_ref + '-' + cell.document_id"
								:class="{ 'notice-report__row--left': row.left_at }"
								:data-test="'notice-report-row-' + row.member_ref">
								<td v-if="index === 0" :rowspan="row.documents.length">
									<bdi>{{ row.display_name }}</bdi>
									<span v-if="row.left_at" class="notice-report__muted notice-report__left" :data-test="'notice-report-left-' + row.member_ref">
										{{ leftText(row) }}
									</span>
									<span v-if="viaText(row)" class="notice-report__muted notice-report__left" :data-test="'notice-report-via-' + row.member_ref">{{ viaText(row) }}</span>
								</td>
								<td v-if="index === 0" :rowspan="row.documents.length">{{ formatDate(row.assigned_at) }}</td>
								<td>{{ documentTitle(cell.document_id) }}</td>
								<td>{{ formatDate(cell.due_at) }}</td>
								<td>
									<span class="notice-report__chip" :class="'notice-report__chip--' + cell.status" :data-test="'notice-report-status-' + row.member_ref + '-' + cell.document_id">
										{{ statusLabel(cell.status) }}
									</span>
									<span v-if="cell.days_late" class="notice-report__muted">{{ t('learning', 'Tage zu spät: {n}', { n: cell.days_late }) }}</span>
								</td>
								<td>{{ formatDate(cell.confirmed_at) }}</td>
								<td>{{ cell.confirmed_version_no ? cell.confirmed_version_no : (cell.last_confirmed_version_no ? t('learning', 'zuletzt {n}', { n: cell.last_confirmed_version_no }) : '') }}</td>
							</tr>
						</template>
					</tbody>
				</table>
			</div>
			<p class="notice-report__muted">
				{{ t('learning', 'Zeiten in der Zeitzone des Aushangs: {tz}', { tz: report.timezone }) }}
			</p>
			<p v-if="report.rows.length > 0" class="notice-report__muted" data-test="notice-report-detection-note">
				{{ t('learning', 'Zeiten aus dem Abgleich (Gruppen, Änderungen in Dateien) sind Erkennungszeiten (bis zu 15 Minuten später).') }}
			</p>
		</template>
	</section>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import { NOTICE_REPORT_FILTERS, formatNoticeDate, noticeBarParts, noticeGroupNames, noticeLeftReasonLabel, noticeStatusLabel } from '../utils/noticeView.js'
import { fetchNoticeReport } from '../services/noticeApi.js'

/**
 * Course type "notice": who has confirmed what, and by when. Per document the current version,
 * a stacked bar and the counts; per person the state of every document. The status and
 * document filters are applied by the server (the same source as the later exports). A failed
 * load says so; it never shows an empty "all fine" table.
 */
export default {
	name: 'NoticeReport',

	components: { NcButton },

	props: {
		courseId: {
			type: Number,
			required: true,
		},
		// bumped by the parent after a change of the people, to read the report again
		reloadKey: {
			type: Number,
			default: 0,
		},
	},

	data() {
		return {
			report: null,
			loadFailed: false,
			status: '',
			documentId: null,
			// every document of the notice, also while a document filter is set
			allDocuments: [],
			filters: NOTICE_REPORT_FILTERS,
			seq: 0,
		}
	},

	watch: {
		reloadKey() {
			this.load()
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		t,
		statusLabel: noticeStatusLabel,
		barParts: noticeBarParts,

		// every time of the report is shown in the notice's timezone, as the line below the table says
		formatDate(seconds) {
			return formatNoticeDate(seconds, this.report?.timezone)
		},

		// through which linked groups a person is assigned now ("über Gruppe X"); empty when directly only
		viaText(row) {
			const names = noticeGroupNames(row?.via?.groups, this.report?.groups)
			if (names.length === 0) return ''
			return row.via.direct
				? t('learning', 'direkt und über Gruppe {groups}', { groups: names.join(', ') })
				: t('learning', 'über Gruppe {groups}', { groups: names.join(', ') })
		},

		// "ausgeschieden am …" with the reason (left_reason), so a deletion, an unlink and a removal differ
		leftText(row) {
			const text = t('learning', 'ausgeschieden am {date}', { date: this.formatDate(row.left_at) })
			const reason = noticeLeftReasonLabel(row.left_reason ?? null)
			return reason ? text + ' (' + reason + ')' : text
		},

		documentTitle(documentId) {
			return this.allDocuments.find((doc) => doc.document_id === documentId)?.title || ''
		},

		countsText(counts) {
			return t('learning', '{assigned} zugewiesen: {on_time} rechtzeitig, {late} verspätet, {open} offen, {overdue} überfällig; {left} ausgeschieden', {
				assigned: counts?.assigned ?? 0,
				on_time: counts?.on_time ?? 0,
				late: counts?.late ?? 0,
				open: counts?.open ?? 0,
				overdue: counts?.overdue ?? 0,
				left: counts?.left ?? 0,
			})
		},

		async load() {
			const seq = ++this.seq
			this.loadFailed = false
			try {
				const report = await fetchNoticeReport(this.courseId, { status: this.status, documentId: this.documentId })
				if (seq !== this.seq) return
				this.report = {
					published: report?.published === true,
					documents: Array.isArray(report?.documents) ? report.documents : [],
					rows: Array.isArray(report?.rows) ? report.rows : [],
					groups: Array.isArray(report?.groups) ? report.groups : [],
					timezone: report?.timezone || '',
					sync_error: typeof report?.sync_error === 'string' ? report.sync_error : null,
				}
				if (this.documentId === null) {
					this.allDocuments = this.report.documents
				}
			} catch (e) {
				if (seq !== this.seq) return
				this.report = null
				this.loadFailed = true
			}
		},
	},
}
</script>

<style scoped>
.notice-report {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.notice-report__head {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	justify-content: space-between;
	gap: 8px;
}

.notice-report__title {
	margin: 0;
}

.notice-report__filters {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.notice-report__filter {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.notice-report__muted {
	color: var(--color-text-maxcontrast);
	margin: 0;
}

.notice-report__error,
.notice-report__warning {
	color: var(--color-error-text);
	margin: 0;
}

.notice-report__doc-title {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 12px;
	margin: 0;
}

.notice-report__bar {
	display: flex;
	block-size: 10px;
	border-radius: var(--border-radius-pill);
	overflow: hidden;
	background: var(--color-background-dark);
	margin-block: 4px;
}

.notice-report__bar-part--on_time {
	background: var(--color-success);
}

.notice-report__bar-part--late {
	background: var(--color-warning);
}

.notice-report__bar-part--open {
	background: var(--color-border-dark);
}

.notice-report__bar-part--overdue {
	background: var(--color-error);
}

.notice-report__counts {
	margin: 0;
}

.notice-report__table-wrap {
	overflow-x: auto;
}

.notice-report__table {
	inline-size: 100%;
	border-collapse: collapse;
}

.notice-report__table th,
.notice-report__table td {
	text-align: start;
	padding-block: 6px;
	padding-inline: 8px;
	border-block-end: 1px solid var(--color-border);
	vertical-align: top;
}

.notice-report__row--left td {
	color: var(--color-text-maxcontrast);
}

.notice-report__left {
	display: block;
}

.notice-report__chip {
	border: 1px solid transparent;
	display: inline-block;
	padding-block: 2px;
	padding-inline: 8px;
	border-radius: var(--border-radius-pill);
	background: var(--color-background-dark);
	font-weight: 600;
}

.notice-report__chip--on_time {
	background: var(--color-main-background);
	border: 1px solid var(--color-success);
	color: var(--color-success-text);
}

.notice-report__chip--late {
	background: var(--color-main-background);
	border: 1px solid var(--color-warning);
	color: var(--color-warning-text);
}

.notice-report__chip--overdue {
	background: var(--color-main-background);
	border: 1px solid var(--color-error);
	color: var(--color-error-text);
}
</style>
