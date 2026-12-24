<template>
	<section class="notice-report" data-test="notice-report">
		<div class="notice-report__head">
			<h4 class="notice-report__title">
				{{ t('learning', 'Bericht') }}
			</h4>
			<div class="notice-report__filters">
				<!-- a group, because NcActions drops its aria-label as soon as it has a menu name -->
				<div class="notice-report__filter" role="group" :aria-labelledby="'notice-report-status-label-' + courseId">
					<span :id="'notice-report-status-label-' + courseId">{{ t('learning', 'Status') }}</span>
					<NcActions
						force-menu
						variant="secondary"
						:menu-name="statusSummary"
						data-test="notice-report-status">
						<NcActionCheckbox
							:model-value="allStatuses"
							data-test="notice-report-status-all"
							@update:model-value="toggleAll">
							{{ t('learning', 'Alle') }}
						</NcActionCheckbox>
						<NcActionSeparator />
						<NcActionCheckbox
							v-for="value in filters"
							:key="value"
							:model-value="statuses.includes(value)"
							:data-test="'notice-report-status-option-' + value"
							@update:model-value="toggleStatus(value, $event)">
							{{ statusLabel(value) }}
						</NcActionCheckbox>
					</NcActions>
				</div>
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

			<!-- remind everyone with something open: the count ignores the filters (the server's) -->
			<div v-if="report.published" class="notice-report__remind" data-test="notice-report-remind">
				<NcButton
					variant="secondary"
					:disabled="!canRemind"
					data-test="notice-report-remind-button"
					@click="remind">
					{{ reminding ? t('learning', 'Wird erinnert …') : n('learning', '%n offene Person erinnern', 'Alle %n Offenen erinnern', openToRemind) }}
				</NcButton>
				<span v-if="remindArchived" class="notice-report__muted" data-test="notice-report-remind-archived">
					{{ t('learning', 'Archivierte Aushänge verschicken keine Erinnerungen.') }}
				</span>
				<span v-else-if="remindBlockedUntil" class="notice-report__muted" data-test="notice-report-remind-next">
					{{ t('learning', 'Wieder möglich ab {time}', { time: formatDateTime(remindBlockedUntil) }) }}
				</span>
				<span v-else-if="openToRemind === 0" class="notice-report__muted" data-test="notice-report-remind-none">
					{{ t('learning', 'Niemand hat etwas offen.') }}
				</span>
				<p v-if="remindResult" class="notice-report__muted notice-report__remind-result" role="status" data-test="notice-report-remind-result">
					{{ remindResult }}
				</p>
				<p v-if="remindError" class="notice-report__error notice-report__remind-result" role="alert" data-test="notice-report-remind-error">
					{{ remindError }}
				</p>
			</div>

			<div class="notice-report__export">
				<NcButton
					variant="tertiary"
					:disabled="statuses.length === 0"
					data-test="notice-report-csv"
					@click="exportCsv">
					{{ t('learning', 'Als CSV exportieren') }}
				</NcButton>
				<NcButton
					v-if="report.pdf_available === true"
					variant="tertiary"
					:disabled="pdfBusy || pdfTooMany || statuses.length === 0"
					data-test="notice-report-pdf"
					@click="exportPdf">
					{{ pdfBusy ? t('learning', 'PDF wird erstellt …') : t('learning', 'Als PDF exportieren') }}
				</NcButton>
				<p v-if="report.pdf_available === true && pdfTooMany" class="notice-report__muted notice-report__export-note" data-test="notice-report-pdf-too-many">
					{{ pdfTooManyText }}
				</p>
				<p v-if="pdfError" class="notice-report__error notice-report__export-note" role="alert" data-test="notice-report-pdf-error">
					{{ pdfError }}
				</p>
			</div>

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

			<p v-if="statuses.length === 0" class="notice-report__muted" role="status" data-test="notice-report-no-status">
				{{ t('learning', 'Kein Status ausgewählt.') }}
			</p>
			<p v-else-if="report.rows.length === 0" class="notice-report__muted" data-test="notice-report-empty">
				{{ loadedFilters.status ? t('learning', 'Niemand in dieser Auswahl.') : t('learning', 'Noch niemand zugewiesen.') }}
			</p>
			<div
				v-else
				class="notice-report__table-wrap"
				role="region"
				:aria-label="t('learning', 'Bericht')"
				tabindex="0"
				data-scroll-x>
				<table class="notice-report__table" data-test="notice-report-table">
					<thead>
						<tr>
							<th scope="col" class="notice-report__person">{{ t('learning', 'Person') }}</th>
							<th scope="col">{{ t('learning', 'Zugewiesen seit') }}</th>
							<th scope="col">{{ t('learning', 'Dokument') }}</th>
							<th scope="col">{{ t('learning', 'Fällig am') }}</th>
							<th scope="col">{{ t('learning', 'Status') }}</th>
							<th scope="col">{{ t('learning', 'Bestätigt am') }}</th>
							<th scope="col">{{ t('learning', 'Version') }}</th>
							<th scope="col">{{ t('learning', 'Letzte Erinnerung') }}</th>
						</tr>
					</thead>
					<tbody>
						<template v-for="row in report.rows" :key="row.member_ref">
							<!-- no document yet (people assigned to a draft before the first upload): the person still shows -->
							<tr
								v-if="row.documents.length === 0"
								:class="{ 'notice-report__row--left': row.left_at || row.account_disabled }"
								:data-test="'notice-report-row-' + row.member_ref">
								<td class="notice-report__person">
									<bdi>{{ row.display_name }}</bdi>
									<span v-if="row.left_at" class="notice-report__muted notice-report__left" :data-test="'notice-report-left-' + row.member_ref">
										{{ leftText(row) }}
									</span>
									<span v-if="row.account_disabled" class="notice-report__muted notice-report__left" :data-test="'notice-report-disabled-' + row.member_ref">{{ statusLabel('disabled') }}</span>
									<span v-if="viaText(row)" class="notice-report__muted notice-report__left" :data-test="'notice-report-via-' + row.member_ref">{{ viaText(row) }}</span>
								</td>
								<td>{{ formatDate(row.assigned_at) }}</td>
								<td colspan="6" class="notice-report__muted">
									{{ t('learning', 'Noch kein Dokument hochgeladen.') }}
								</td>
							</tr>
							<tr
								v-for="(cell, index) in row.documents"
								:key="row.member_ref + '-' + cell.document_id"
								:class="{ 'notice-report__row--left': row.left_at || row.account_disabled }"
								:data-test="'notice-report-row-' + row.member_ref">
								<td v-if="index === 0" :rowspan="row.documents.length" class="notice-report__person">
									<bdi>{{ row.display_name }}</bdi>
									<span v-if="row.left_at" class="notice-report__muted notice-report__left" :data-test="'notice-report-left-' + row.member_ref">
										{{ leftText(row) }}
									</span>
									<span v-if="row.account_disabled" class="notice-report__muted notice-report__left" :data-test="'notice-report-disabled-' + row.member_ref">{{ statusLabel('disabled') }}</span>
									<span v-if="viaText(row)" class="notice-report__muted notice-report__left" :data-test="'notice-report-via-' + row.member_ref">{{ viaText(row) }}</span>
								</td>
								<td v-if="index === 0" :rowspan="row.documents.length">{{ formatDate(row.assigned_at) }}</td>
								<td>{{ documentTitle(cell.document_id) }}</td>
								<td>{{ formatDate(cell.due_at) }}</td>
								<td>
									<span class="notice-report__chip" :class="'notice-report__chip--' + rowStatus(row, cell)" :data-test="'notice-report-status-' + row.member_ref + '-' + cell.document_id">
										{{ statusLabel(rowStatus(row, cell)) }}
									</span>
									<span v-if="cell.days_late" class="notice-report__muted">{{ t('learning', 'Tage zu spät: {n}', { n: cell.days_late }) }}</span>
								</td>
								<td>{{ formatDate(cell.confirmed_at) }}</td>
								<td>{{ cell.confirmed_version_no ? cell.confirmed_version_no : (cell.last_confirmed_version_no ? t('learning', 'zuletzt {n}', { n: cell.last_confirmed_version_no }) : '') }}</td>
								<td v-if="index === 0" :rowspan="row.documents.length" :data-test="'notice-report-reminded-' + row.member_ref">
									{{ formatDateTime(row.last_reminded_at) }}
								</td>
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
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { showSuccess } from '@nextcloud/dialogs'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcButton from '@nextcloud/vue/components/NcButton'
import { NOTICE_REPORT_FILTERS, formatNoticeDate, formatNoticeDateTime, noticeBarParts, noticeGroupNames, noticeLeftReasonLabel, noticeReportStatus, noticeStatusLabel } from '../utils/noticeView.js'
import { noticeErrorText } from '../utils/noticeErrors.js'
import { downloadNoticeReportPdf, fetchNoticeReport, noticeReportCsvUrl, remindNotice } from '../services/noticeApi.js'

/**
 * Course type "notice": who has confirmed what, and by when. Per document the current version,
 * a stacked bar and the counts; per person the state of every document. The status and
 * document filters are applied by the server (the same source as the later exports). A failed
 * load says so; it never shows an empty "all fine" table.
 */
export default {
	name: 'NoticeReport',

	components: { NcActionCheckbox, NcActions, NcActionSeparator, NcButton },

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
			// the ticked states; all of them = no filter
			statuses: [...NOTICE_REPORT_FILTERS],
			documentId: null,
			// every document of the notice, also while a document filter is set
			allDocuments: [],
			// the filters the report on screen was loaded with: the CSV is that list
			loadedFilters: { status: '', documentId: null },
			filters: NOTICE_REPORT_FILTERS,
			seq: 0,
			reminding: false,
			remindResult: '',
			remindError: '',
			pdfBusy: false,
			pdfError: '',
			// moves on by itself, so "wieder möglich ab" ends when its time has come
			nowMs: Date.now(),
			clock: null,
		}
	},

	computed: {
		allStatuses() {
			return this.statuses.length === this.filters.length
		},
		// the filter as the server reads it: comma separated, empty = everyone
		statusFilter() {
			return this.allStatuses ? '' : this.statuses.join(',')
		},
		statusSummary() {
			if (this.allStatuses) return t('learning', 'Alle')
			if (this.statuses.length === 1) return noticeStatusLabel(this.statuses[0])
			return t('learning', '{n} von {total} ausgewählt', { n: this.statuses.length, total: this.filters.length })
		},
		// people assigned now with something open or overdue, whatever the filters show
		openToRemind() {
			return this.report?.remind?.open ?? 0
		},
		// the next manual reminder is possible from then (unix seconds), or null = now
		remindBlockedUntil() {
			const next = this.report?.remind?.next_possible_at
			return next && next * 1000 > this.nowMs ? next : null
		},
		// an archived notice reminds nobody (the server refuses), so the button is not offered
		remindArchived() {
			return this.report?.remind?.archived === true
		},
		// the lines of the PDF (and the CSV): one per person and document, as NoticeReportCsv::lines()
		pdfLines() {
			return (this.report?.rows || []).reduce((sum, row) => sum + (Array.isArray(row.documents) ? row.documents.length : 0), 0)
		},
		// above the server's cap the PDF would answer 413: say so before the click (the server decides)
		pdfTooMany() {
			const max = this.report?.pdf_max_rows
			return max !== null && max !== undefined && this.pdfLines > max
		},
		pdfTooManyText() {
			return noticeErrorText({ response: { data: { error: 'too_many_rows', max_rows: this.report?.pdf_max_rows } } })
		},
		canRemind() {
			return !this.reminding && !this.remindArchived && this.openToRemind > 0 && !this.remindBlockedUntil
		},
	},

	watch: {
		reloadKey() {
			this.load()
		},
	},

	mounted() {
		this.load()
		this.clock = setInterval(() => { this.nowMs = Date.now() }, 30000)
	},

	beforeUnmount() {
		clearInterval(this.clock)
	},

	methods: {
		t,
		n,
		statusLabel: noticeStatusLabel,
		barParts: noticeBarParts,
		rowStatus: noticeReportStatus,

		toggleStatus(value, ticked) {
			// in the order of the list, whatever the order of the clicks
			this.setStatuses(this.filters.filter((status) => (status === value ? ticked : this.statuses.includes(status))))
		},

		toggleAll(ticked) {
			this.setStatuses(ticked ? [...this.filters] : [])
		},

		// nothing ticked lists nobody; there is nothing to ask the server for
		setStatuses(statuses) {
			this.statuses = statuses
			if (statuses.length > 0) this.load()
		},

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

		formatDateTime(seconds) {
			return formatNoticeDateTime(seconds, this.report?.timezone)
		},

		/**
		 * "Remind everyone who has not confirmed": asks first, then shows the server's numbers
		 * (never its own count); during the cooldown the server says from when it is possible.
		 */
		async remind() {
			if (!this.canRemind) return
			const count = this.openToRemind
			if (!window.confirm(n('learning', '%n Person hat noch etwas offen und bekommt eine Erinnerung mit dem Text des Aushangs. Jetzt erinnern?', '%n Personen haben noch etwas offen. Sie bekommen eine Erinnerung mit dem Text des Aushangs. Jetzt erinnern?', count))) {
				return
			}
			this.reminding = true
			this.remindResult = ''
			this.remindError = ''
			try {
				const result = await remindNotice(this.courseId)
				let text = t('learning', 'Erinnert: {sent}. Nicht erinnert: {confirmed} bereits bestätigt, {disabled} deaktiviert.', {
					sent: result?.sent ?? 0,
					confirmed: result?.skipped_confirmed ?? 0,
					disabled: result?.skipped_disabled ?? 0,
				})
				if (result?.failed) {
					text += ' ' + t('learning', 'Nicht zustellbar: {failed}.', { failed: result.failed })
				}
				this.remindResult = text
				showSuccess(text)
				if (this.report) {
					this.report.remind = { ...(this.report.remind || {}), next_possible_at: result?.next_possible_at ?? null }
				}
				this.nowMs = Date.now()
				await this.load()
			} catch (e) {
				const status = e?.response?.status
				const next = e?.response?.data?.next_possible_at
				if (status === 429 && next) {
					if (this.report) {
						this.report.remind = { ...(this.report.remind || {}), next_possible_at: next }
					}
					this.nowMs = Date.now()
					this.remindError = t('learning', 'Erinnern ist wieder möglich ab {time}.', { time: this.formatDateTime(next) })
				} else if (status === 429) {
					this.remindError = t('learning', 'Gerade wurde zu oft erinnert. Bitte versuche es später noch einmal.')
				} else if (e?.response?.data?.error === 'archived') {
					// archived meanwhile: the shared text is about the group sync, this is about reminders
					this.remindError = t('learning', 'Archivierte Aushänge verschicken keine Erinnerungen.')
					if (this.report) {
						this.report.remind = { ...(this.report.remind || {}), archived: true, open: 0 }
					}
				} else {
					this.remindError = noticeErrorText(e)
				}
			} finally {
				this.reminding = false
			}
		},

		// the list on screen as CSV: the filters it was loaded with, not edits that have not loaded yet
		exportCsv() {
			window.location.href = noticeReportCsvUrl(this.courseId, this.loadedFilters)
		},

		/**
		 * The same list as PDF (only offered when the server has the PDF library). Fetched, not
		 * opened: an error (too many lines, no library, a failed render) is shown here in words,
		 * and the page with the report stays.
		 */
		async exportPdf() {
			if (this.pdfBusy || this.pdfTooMany) return
			this.pdfBusy = true
			this.pdfError = ''
			try {
				const { blob, name } = await downloadNoticeReportPdf(this.courseId, this.loadedFilters)
				const url = URL.createObjectURL(blob)
				const link = document.createElement('a')
				link.href = url
				link.download = name
				document.body.appendChild(link)
				link.click()
				link.remove()
				setTimeout(() => URL.revokeObjectURL(url), 0)
			} catch (e) {
				this.pdfError = e?.response?.status === 429
					? t('learning', 'Gerade wurde zu oft exportiert. Bitte versuche es in einer Minute noch einmal.')
					: noticeErrorText(e)
			} finally {
				this.pdfBusy = false
			}
		},

		documentTitle(documentId) {
			return this.allDocuments.find((doc) => doc.document_id === documentId)?.title || ''
		},

		countsText(counts) {
			const text = t('learning', '{assigned} zugewiesen: {on_time} rechtzeitig, {late} verspätet, {open} offen, {overdue} überfällig; {left} ausgeschieden', {
				assigned: counts?.assigned ?? 0,
				on_time: counts?.on_time ?? 0,
				late: counts?.late ?? 0,
				open: counts?.open ?? 0,
				overdue: counts?.overdue ?? 0,
				left: counts?.left ?? 0,
			})
			// assigned, but the account is disabled: they cannot confirm, so they are not in the numbers before
			return counts?.disabled > 0
				? text + ' · ' + t('learning', '{disabled} mit deaktiviertem Konto', { disabled: counts.disabled })
				: text
		},

		async load() {
			const seq = ++this.seq
			this.loadFailed = false
			const filters = { status: this.statusFilter, documentId: this.documentId }
			try {
				const report = await fetchNoticeReport(this.courseId, filters)
				if (seq !== this.seq) return
				this.loadedFilters = filters
				// a PDF error belongs to the list it was asked for
				this.pdfError = ''
				this.report = {
					published: report?.published === true,
					documents: Array.isArray(report?.documents) ? report.documents : [],
					rows: Array.isArray(report?.rows) ? report.rows : [],
					groups: Array.isArray(report?.groups) ? report.groups : [],
					timezone: report?.timezone || '',
					sync_error: typeof report?.sync_error === 'string' ? report.sync_error : null,
					// the server has the PDF library (otherwise its route answers 503)
					pdf_available: report?.pdf_available === true,
					// the most lines the PDF takes (413 above), null when the server does not say
					pdf_max_rows: Number(report?.pdf_max_rows) > 0 ? Number(report.pdf_max_rows) : null,
					remind: {
						open: Number(report?.remind?.open) || 0,
						next_possible_at: Number(report?.remind?.next_possible_at) || null,
						archived: report?.remind?.archived === true,
					},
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
.notice-report__remind {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 12px;
}

.notice-report__remind-result {
	flex-basis: 100%;
}

.notice-report__export {
	display: flex;
	flex-wrap: wrap;
	justify-content: flex-end;
}

.notice-report__export-note {
	flex-basis: 100%;
	text-align: end;
	margin: 0;
}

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

.notice-report__table-wrap:focus-visible {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
}

.notice-report__table {
	inline-size: 100%;
	/* not "collapse": a sticky cell leaves its collapsed border behind while the rest scrolls */
	border-collapse: separate;
	border-spacing: 0;
}

/* The person stays in view while the columns scroll. A class, not :first-child: with a rowspan the
   first cell of the following rows is the document. */
.notice-report__person {
	position: sticky;
	inset-inline-start: 0;
	z-index: 1;
	background: var(--color-main-background);
	min-inline-size: 110px;
	max-inline-size: min(45vw, 320px);
	overflow-wrap: anywhere;
	border-inline-end: 1px solid var(--color-border);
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
