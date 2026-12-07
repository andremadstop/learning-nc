import { describe, expect, it } from 'vitest'

import {
	isSafeAppUrl, normalizeUiAction, normalizeMaterialItems, routeForNavigate, NAV_VIEWS,
} from '../../src/utils/tutorUiAction.js'

const REF = 'm' + 'a'.repeat(32)
const doc = (extra = {}) => ({
	type: 'open_document', label: 'L',
	target: { origin: 'course_material', title: 'T', chapter: null, excerpt: 'x', url: null, file_type: null, ...extra },
})

describe('open_document from a knowledge folder', () => {
	it('never carries a url or file type, whatever the server sent', () => {
		const out = normalizeUiAction(doc({ origin: 'knowledge_folder', url: '/apps/learning/api/x', file_type: 'pdf' }))
		expect(out.target).toMatchObject({ origin: 'knowledge_folder', url: null, file_type: null, excerpt: 'x' })
	})
	it('keeps the link of course material', () => {
		const out = normalizeUiAction(doc({ url: '/apps/learning/api/x', file_type: 'pdf' }))
		expect(out.target).toMatchObject({ url: '/apps/learning/api/x', file_type: 'pdf' })
	})
})

describe('isSafeAppUrl', () => {
	it.each([
		['/index.php/apps/learning/api/x', true],
		['//evil.tld/x', false],
		['https://evil.tld/apps/learning/', false],
		['javascript:alert(1)', false],
		['/other/app', false],
		['/index.php/apps/files/ajax/x?y=/apps/learning/', false],
		['/apps/learning/../../index.php/settings/x', false],
		['/apps/learning/%2e%2e/x', false],
		['/apps/learning/api/x?a=1', true],
		['/apps/learning/a b', false],
		['/apps/learning/a\\b', false],
		[null, false],
	])('%s -> %s', (url, ok) => {
		expect(isSafeAppUrl(url)).toBe(ok)
	})
})

describe('normalizeUiAction', () => {
	it('ignores unknown types, missing targets and foreign origins', () => {
		expect(normalizeUiAction({ type: 'run_js', target: {} })).toBeNull()
		expect(normalizeUiAction({ type: 'open_document', label: 'x' })).toBeNull()
		expect(normalizeUiAction(null)).toBeNull()
		expect(normalizeUiAction(doc({ origin: 'web' }))).toBeNull()
		expect(normalizeUiAction(doc())).toMatchObject({ type: 'open_document', target: { origin: 'course_material', excerpt: 'x' } })
	})

	it.each(['//evil.tld/x', 'https://evil.tld/apps/learning/', 'javascript:alert(1)', '/other/app'])('rejects url %s', (url) => {
		expect(normalizeUiAction(doc({ url, file_type: 'pdf' }))).toBeNull()
		expect(normalizeUiAction({ type: 'show_image', label: 'i', target: { origin: 'course_media', title: 'i', url, alt: 'a' } })).toBeNull()
		expect(normalizeUiAction({ type: 'play_video', label: 'a', target: { origin: 'course_media', title: 'a', player: 'audio', url } })).toBeNull()
	})

	it('accepts a safe url and rejects an unknown file type', () => {
		const url = '/index.php/apps/learning/api/courses/1/documents/2/download'
		expect(normalizeUiAction(doc({ url, file_type: 'pdf' })).target.url).toBe(url)
		expect(normalizeUiAction(doc({ url, file_type: 'exe' }))).toBeNull()
	})

	it('validates the video player and ids', () => {
		const v = (target) => normalizeUiAction({ type: 'play_video', label: 'v', target: { origin: 'course_media', title: 'v', media: 'video', ...target } })
		expect(v({ player: 'nc-files', content_id: 5 }).target).toMatchObject({ player: 'nc-files', content_id: 5, start_seconds: null })
		expect(v({ player: 'nc-files', content_id: 0 })).toBeNull()
		expect(v({ player: 'youtube-nocookie', content_id: 5, embed_id: 'dQw4w9WgXcQ' })).not.toBeNull()
		expect(v({ player: 'youtube-nocookie', content_id: 5, embed_id: '"><script>' })).toBeNull()
		expect(v({ player: 'vimeo', content_id: 5, embed_id: null })).toBeNull()
		expect(v({ player: 'flash', content_id: 5 })).toBeNull()
		expect(v({ player: 'audio', url: '/index.php/apps/learning/x.mp3', media: 'audio' }).target.url).toBe('/index.php/apps/learning/x.mp3')
		// start_seconds from the server is never carried over
		expect(v({ player: 'nc-files', content_id: 5, start_seconds: 30 }).target.start_seconds).toBeNull()
	})

	it('navigate needs a known view and an integer course id for course views', () => {
		expect(normalizeUiAction({ type: 'navigate', view: 'exam' })).toBeNull()
		expect(normalizeUiAction({ type: 'navigate', view: 'course_training', params: { courseId: '4' } })).toBeNull()
		expect(normalizeUiAction({ type: 'navigate', view: 'course_training', params: { courseId: 1.5 } })).toBeNull()
		expect(normalizeUiAction({ type: 'navigate', view: 'course_training', params: {} })).toBeNull()
		expect(normalizeUiAction({ type: 'navigate', view: 'skill_map', label: 'S' })).toMatchObject({ view: 'skill_map', params: { courseId: null } })
	})
})

describe('routeForNavigate', () => {
	it('maps all six views to fixed routes', () => {
		const out = Object.fromEntries(NAV_VIEWS.map((view) => [view, routeForNavigate({ type: 'navigate', view, params: { courseId: 7 } })]))
		expect(out).toEqual({
			tutor: { name: 'tutor' },
			skill_map: { name: 'skill-map' },
			course_materials: { name: 'course-tab', params: { id: '7', tab: 'materials' } },
			course_training: { name: 'course-tab', params: { id: '7', tab: 'training' } },
			course_leitner: { name: 'course-tab', params: { id: '7', tab: 'leitner' } },
			course_progress: { name: 'course-tab', params: { id: '7', tab: 'my-progress' } },
		})
	})
	it('returns null for anything else', () => {
		expect(routeForNavigate({ type: 'navigate', view: 'settings' })).toBeNull()
		expect(routeForNavigate({ type: 'open_document' })).toBeNull()
	})
})

describe('normalizeMaterialItems', () => {
	it('drops foreign kinds, origins and refs and caps at 8', () => {
		const ok = { ref: REF, kind: 'tip', origin: 'pool_feedback', title: 'Tip', detail: null }
		expect(normalizeMaterialItems([
			ok,
			{ ...ok, kind: 'card' },
			{ ...ok, origin: 'web' },
			{ ...ok, ref: '../1' },
			{ ...ok, ref: 'm' + 'A'.repeat(32) },
			{ ...ok, title: 5 },
			null,
		])).toEqual([ok])
		expect(normalizeMaterialItems(Array(12).fill(ok))).toHaveLength(8)
		expect(normalizeMaterialItems(undefined)).toEqual([])
	})
})
