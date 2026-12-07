import { t } from '@nextcloud/l10n'
import { getRootUrl } from '@nextcloud/router'

/**
 * The tutor can ask the page to show material or to open an app view (`ui_action`). The server
 * decides and checks access; this module only validates what arrives and maps it to fixed local
 * targets. Nothing the server sends is ever used as a route name, a component or a free URL.
 */

export const ORIGINS = ['course_material', 'pool_feedback', 'course_media', 'knowledge_folder']
export const ITEM_KINDS = ['document', 'image', 'audio', 'video', 'tip']
export const NAV_VIEWS = ['tutor', 'skill_map', 'course_materials', 'course_training', 'course_leitner', 'course_progress']
const PLAYERS = ['nc-files', 'youtube-nocookie', 'vimeo', 'audio']
const COURSE_TABS = {
	course_materials: 'materials',
	course_training: 'training',
	course_leitner: 'leitner',
	course_progress: 'my-progress',
}
const REF_RE = /^m[0-9a-f]{32}$/
const EMBED_RE = /^[A-Za-z0-9_-]{1,64}$/
const MAX_ITEMS = 8

export function originLabel(origin) {
	if (origin === 'course_material') return t('learning', 'Course material')
	if (origin === 'pool_feedback') return t('learning', 'Card feedback')
	if (origin === 'course_media') return t('learning', 'Course media')
	if (origin === 'knowledge_folder') return t('learning', 'Knowledge folder')
	return ''
}

/**
 * A same-app, relative URL: nothing else is ever put into an href or src. The path (not the
 * query) must start with this app's route base, with or without index.php, and may not climb.
 */
export function isSafeAppUrl(url) {
	if (typeof url !== 'string' || !url.startsWith('/') || url.startsWith('//') || /\s/.test(url) || url.includes('\\')) {
		return false
	}
	const path = url.split(/[?#]/)[0]
	if (/(^|\/)(\.|%2e){1,2}(\/|$)/i.test(path) || /%2f|%5c/i.test(path)) {
		return false
	}
	const root = (getRootUrl() || '').replace(/\/$/, '')
	return path.startsWith(root + '/apps/learning/') || path.startsWith(root + '/index.php/apps/learning/')
}

const isPosInt = (v) => Number.isInteger(v) && v > 0
const str = (v) => (typeof v === 'string' ? v : '')
const strOrNull = (v) => (typeof v === 'string' ? v : null)

function normalizeTarget(type, target, label) {
	if (!target || typeof target !== 'object' || Array.isArray(target) || !ORIGINS.includes(target.origin)) {
		return null
	}
	const base = { origin: target.origin, title: str(target.title) || label }
	if (type === 'open_document') {
		if (target.url !== null && target.url !== undefined && !isSafeAppUrl(target.url)) return null
		const fileType = target.file_type ?? null
		if (!['pdf', 'markdown', null].includes(fileType)) return null
		// a knowledge folder is never a file the learner may open: no link, whatever the server sent
		const noFile = target.origin === 'knowledge_folder'
		return {
			...base,
			chapter: strOrNull(target.chapter),
			excerpt: strOrNull(target.excerpt),
			url: noFile ? null : (target.url ?? null),
			file_type: noFile ? null : fileType,
		}
	}
	if (type === 'show_image') {
		if (!isSafeAppUrl(target.url)) return null
		return { ...base, url: target.url, alt: str(target.alt) || base.title }
	}
	// play_video
	if (!PLAYERS.includes(target.player)) return null
	const out = {
		...base,
		media: target.media === 'audio' ? 'audio' : 'video',
		player: target.player,
		content_id: null,
		embed_id: null,
		url: null,
		duration_seconds: Number.isInteger(target.duration_seconds) && target.duration_seconds >= 0 ? target.duration_seconds : null,
		start_seconds: null,
	}
	if (target.player === 'nc-files') {
		if (!isPosInt(target.content_id)) return null
		out.content_id = target.content_id
	} else if (target.player === 'audio') {
		if (!isSafeAppUrl(target.url)) return null
		out.url = target.url
	} else {
		if (!isPosInt(target.content_id) || typeof target.embed_id !== 'string' || !EMBED_RE.test(target.embed_id)) return null
		out.content_id = target.content_id
		out.embed_id = target.embed_id
	}
	return out
}

/** @return {object|null} a clean action, or null when anything is off (then nothing happens) */
export function normalizeUiAction(action) {
	if (!action || typeof action !== 'object' || Array.isArray(action)) return null
	const { type } = action
	const label = str(action.label)
	if (type === 'navigate') {
		if (!NAV_VIEWS.includes(action.view)) return null
		let courseId = null
		if (action.view.startsWith('course_')) {
			courseId = action.params?.courseId
			if (!isPosInt(courseId)) return null
		}
		return { type, view: action.view, params: { courseId }, label }
	}
	if (!['open_document', 'show_image', 'play_video'].includes(type)) return null
	const target = normalizeTarget(type, action.target, label)
	return target ? { type, label, target } : null
}

export function normalizeMaterialItems(items) {
	if (!Array.isArray(items)) return []
	const out = []
	for (const item of items) {
		if (out.length >= MAX_ITEMS) break
		if (item && typeof item.ref === 'string' && REF_RE.test(item.ref)
			&& ITEM_KINDS.includes(item.kind) && ORIGINS.includes(item.origin) && typeof item.title === 'string') {
			out.push({ ref: item.ref, kind: item.kind, origin: item.origin, title: item.title, detail: strOrNull(item.detail) })
		}
	}
	return out
}

/** Fixed table: the server only picks the view name, never a route. */
export function routeForNavigate(action) {
	if (!action || action.type !== 'navigate') return null
	if (action.view === 'tutor') return { name: 'tutor' }
	if (action.view === 'skill_map') return { name: 'skill-map' }
	const tab = COURSE_TABS[action.view]
	const courseId = action.params?.courseId
	if (!tab || !isPosInt(courseId)) return null
	return { name: 'course-tab', params: { id: String(courseId), tab } }
}
