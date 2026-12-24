import { getCanonicalLocale, translate as t } from '@nextcloud/l10n'
import { intlLocale } from './relativeTime.js'

/**
 * Course type "notice" in the browser: pure helpers for the learner's view and the report.
 */

/**
 * A date of a notice in the notice's timezone, not the browser's: a due date is 23:59:59 in the
 * notice timezone (NoticeDeadline), so in a browser east of it the plain local date would be the
 * next day. An unknown or missing timezone falls back to the reader's own.
 *
 * @param {number|null} seconds - unix seconds
 * @param {string} [timeZone] - the notice timezone (IANA name), as /me, the report and the course list send it
 * @param {string} [locale] - defaults to the Nextcloud locale
 * @return {string} '' without a time
 */
export function formatNoticeDate(seconds, timeZone, locale) {
	if (!seconds) return ''
	const date = new Date(seconds * 1000)
	const tag = intlLocale(locale || getCanonicalLocale())
	if (timeZone) {
		try {
			return date.toLocaleDateString(tag, { timeZone })
		} catch (e) {
			// an unknown timezone: the reader's own
		}
	}
	return date.toLocaleDateString(tag)
}

/**
 * Calendar days from today to the due day, both taken in the notice's timezone (the deadline is
 * the end of the due day there): 0 on the due day, 1 the day before, negative after it. An
 * unknown or missing timezone falls back to the reader's own.
 *
 * @param {number|null} dueSeconds - unix seconds of the deadline
 * @param {number} nowSeconds - unix seconds of now
 * @param {string} [timeZone] - the notice timezone (IANA name)
 * @return {number|null} null without a deadline
 */
export function noticeDaysLeft(dueSeconds, nowSeconds, timeZone) {
	if (!dueSeconds || nowSeconds === null || nowSeconds === undefined) return null
	let format
	try {
		format = new Intl.DateTimeFormat('en-US', { timeZone: timeZone || undefined, year: 'numeric', month: 'numeric', day: 'numeric' })
	} catch (e) {
		format = new Intl.DateTimeFormat('en-US', { year: 'numeric', month: 'numeric', day: 'numeric' })
	}
	const dayNumber = (seconds) => {
		const parts = Object.fromEntries(format.formatToParts(new Date(seconds * 1000)).map((part) => [part.type, part.value]))
		return Date.UTC(Number(parts.year), Number(parts.month) - 1, Number(parts.day)) / 86400000
	}
	return dayNumber(dueSeconds) - dayNumber(nowSeconds)
}

/**
 * A moment (date and time) in the notice's timezone, e.g. when the next manual reminder is
 * possible. An unknown or missing timezone falls back to the reader's own.
 *
 * @param {number|null} seconds - unix seconds
 * @param {string} [timeZone] - the notice timezone (IANA name)
 * @param {string} [locale] - defaults to the Nextcloud locale
 * @return {string} '' without a time
 */
export function formatNoticeDateTime(seconds, timeZone, locale) {
	if (!seconds) return ''
	const date = new Date(seconds * 1000)
	const tag = intlLocale(locale || getCanonicalLocale())
	const options = { dateStyle: 'short', timeStyle: 'short' }
	if (timeZone) {
		try {
			return date.toLocaleString(tag, { ...options, timeZone })
		} catch (e) {
			// an unknown timezone: the reader's own
		}
	}
	return date.toLocaleString(tag, options)
}

/** The states the server names (NoticeStatus), worst first, and 'left' for the report filter. */
export const NOTICE_STATUSES = Object.freeze(['overdue', 'open', 'late', 'on_time'])
export const NOTICE_REPORT_FILTERS = Object.freeze(['overdue', 'open', 'late', 'on_time', 'disabled', 'left'])

/**
 * The learner's documents of GET /api/notices/{id}/me by content id, so the materials list
 * (keyed by the content id of the required-content row) can put state and due date next to
 * each entry. Rows without content id cannot be matched and are left out.
 *
 * @param {object|null} me - the learner's view
 * @return {Object<number, object>} content id => document
 */
export function noticeDocumentsByContent(me) {
	const out = {}
	for (const doc of me?.documents || []) {
		const id = Number(doc?.content_id)
		if (Number.isFinite(id) && id > 0) {
			out[id] = doc
		}
	}
	return out
}

/**
 * The label of a state (also 'confirmed' of the course list chip, 'disabled' and 'left').
 *
 * @param {string|null} status - on_time, late, open, overdue, disabled, left, confirmed
 * @return {string}
 */
export function noticeStatusLabel(status) {
	switch (status) {
	case 'on_time': return t('learning', 'Rechtzeitig bestätigt')
	case 'late': return t('learning', 'Verspätet bestätigt')
	case 'open': return t('learning', 'Offen')
	case 'overdue': return t('learning', 'Überfällig')
	case 'disabled': return t('learning', 'Konto deaktiviert')
	case 'left': return t('learning', 'Ausgeschieden')
	case 'confirmed': return t('learning', 'Bestätigt')
	default: return t('learning', 'Noch nicht veröffentlicht')
	}
}

/**
 * The state the report shows and filters by for one document of a person: who left is 'left' and
 * a disabled account 'disabled', whatever the document says (as the server counts and filters).
 *
 * @param {object} row - a person of the report
 * @param {object} cell - one of their documents
 * @return {string|null}
 */
export function noticeReportStatus(row, cell) {
	if (row.left_at) return 'left'
	return row.account_disabled ? 'disabled' : cell.status
}

/**
 * Why a person left a notice (left_reason of the ledger).
 *
 * @param {string|null} reason - removed, group_left, group_unlinked, group_deleted, instructor
 * @return {string} empty for an unknown or missing reason
 */
export function noticeLeftReasonLabel(reason) {
	switch (reason) {
	case 'removed': return t('learning', 'entfernt')
	case 'group_left': return t('learning', 'hat die Gruppe verlassen')
	case 'group_unlinked': return t('learning', 'Gruppe nicht mehr zugewiesen')
	case 'group_deleted': return t('learning', 'Gruppe gelöscht')
	case 'instructor': return t('learning', 'jetzt Lehrkraft des Aushangs')
	default: return ''
	}
}

/**
 * The names of the linked groups a person is assigned through, in the order of the list.
 *
 * @param {string[]} groupIds - via.groups of a person
 * @param {Array<{group_id: string, display_name: string}>} groups - the linked groups
 * @return {string[]}
 */
export function noticeGroupNames(groupIds, groups) {
	const names = new Map((groups || []).map((g) => [g.group_id, g.display_name || g.group_id]))
	return (groupIds || []).map((id) => names.get(id) || id)
}

/**
 * The parts of a stacked bar for one document's counts, in a fixed order, without empty parts.
 * Percentages are of the people assigned now (who left or has a disabled account is counted apart).
 *
 * @param {{assigned: number, on_time: number, late: number, open: number, overdue: number}} counts - the server's counts
 * @return {Array<{status: string, count: number, percent: number}>}
 */
export function noticeBarParts(counts) {
	const total = Number(counts?.assigned) || 0
	if (total <= 0) return []
	return ['on_time', 'late', 'open', 'overdue']
		.map((status) => ({ status, count: Number(counts?.[status]) || 0 }))
		.filter((part) => part.count > 0)
		.map((part) => ({ ...part, percent: Math.round((part.count / total) * 1000) / 10 }))
}
