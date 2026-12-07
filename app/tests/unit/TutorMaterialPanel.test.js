import { describe, expect, it, vi } from 'vitest'

vi.mock('../../src/components/MaterialReader.vue', async () => {
	const { defineComponent, h } = await import('vue')
	return { __esModule: true, default: defineComponent({ name: 'MaterialReader', props: ['url', 'fileName'], emits: ['close'], setup: (p) => () => h('div', { class: 'reader-stub', 'data-url': p.url, 'data-name': p.fileName }) }) }
})
vi.mock('../../src/components/VideoPlayer.vue', async () => {
	const { defineComponent, h } = await import('vue')
	return { __esModule: true, default: defineComponent({ name: 'VideoPlayer', props: ['contentId', 'durationSeconds', 'title'], setup: (p) => () => h('div', { class: 'player-stub', 'data-id': String(p.contentId) }) }) }
})
vi.mock('../../src/components/VideoConsentOverlay.vue', async () => {
	const { defineComponent, h } = await import('vue')
	return { __esModule: true, default: defineComponent({ name: 'VideoConsentOverlay', props: ['sourceType', 'embedId', 'contentId', 'title', 'durationSeconds'], setup: (p) => () => h('div', { class: 'consent-stub', 'data-src': p.sourceType, 'data-embed': p.embedId }) }) }
})

import { mount, flush } from './helpers/mountLite.js'
import TutorMaterialPanel from '../../src/components/tutor/TutorMaterialPanel.vue'

const URL = '/index.php/apps/learning/api/courses/1/documents/2/download'
const doc = (extra) => ({ type: 'open_document', label: 'Doc', target: { origin: 'course_material', title: 'Doc', chapter: 'Ch 1', excerpt: 'Some text', url: null, file_type: null, ...extra } })
const video = (extra) => ({ type: 'play_video', label: 'V', target: { origin: 'course_media', title: 'V', media: 'video', content_id: null, embed_id: null, url: null, duration_seconds: 60, start_seconds: null, ...extra } })

describe('TutorMaterialPanel', () => {
	it('shows the excerpt as text, never as HTML', () => {
		const w = mount(TutorMaterialPanel, { props: { action: doc({ excerpt: '<img src=x onerror=alert(1)><b>bold</b>' }) } })
		expect(w.find('blockquote').text()).toContain('<b>bold</b>')
		expect(w.find('blockquote img').exists()).toBe(false)
		expect(w.find('section').attributes('role')).toBe('region')
		expect(w.text()).toContain('Ch 1')
		expect(w.text()).toContain('Course material')
	})

	it('opens a pdf in a new tab with noopener', () => {
		const w = mount(TutorMaterialPanel, { props: { action: doc({ url: URL, file_type: 'pdf' }) } })
		const a = w.find('a')
		expect(a.attributes('href')).toBe(URL)
		expect(a.attributes('target')).toBe('_blank')
		expect(a.attributes('rel')).toBe('noopener noreferrer')
	})

	it('opens a markdown document in the reader', async () => {
		const w = mount(TutorMaterialPanel, { props: { action: doc({ url: URL, file_type: 'markdown' }) } })
		expect(w.find('.reader-stub').exists()).toBe(false)
		await w.findAll('button').find((b) => b.text() === 'Open document').trigger('click')
		await flush(); await flush()
		const reader = w.find('.reader-stub')
		expect(reader.attributes('data-url')).toBe(URL)
		expect(reader.attributes('data-name')).toBe('Doc')
	})

	it('shows an image with alt text', () => {
		const w = mount(TutorMaterialPanel, { props: { action: { type: 'show_image', label: 'P', target: { origin: 'course_media', title: 'P', url: '/index.php/apps/learning/img/3', alt: 'A picture' } } } })
		const img = w.find('img')
		expect(img.attributes('src')).toBe('/index.php/apps/learning/img/3')
		expect(img.attributes('alt')).toBe('A picture')
	})

	it('plays nc-files video, consent overlay for third parties and plain audio', async () => {
		let w = mount(TutorMaterialPanel, { props: { action: video({ player: 'nc-files', content_id: 7 }) } })
		await flush(); await flush()
		expect(w.find('.player-stub').attributes('data-id')).toBe('7')

		w = mount(TutorMaterialPanel, { props: { action: video({ player: 'youtube-nocookie', content_id: 8, embed_id: 'abc_123' }) } })
		await flush(); await flush()
		expect(w.find('.consent-stub').attributes('data-src')).toBe('youtube-nocookie')
		expect(w.find('.consent-stub').attributes('data-embed')).toBe('abc_123')

		w = mount(TutorMaterialPanel, { props: { action: video({ media: 'audio', player: 'audio', url: '/index.php/apps/learning/a.mp3' }) } })
		const audio = w.find('audio')
		expect(audio.attributes('src')).toBe('/index.php/apps/learning/a.mp3')
		expect(audio.attributes('controls')).toBeDefined()
		expect(audio.attributes('preload')).toBe('none')
	})

	it('emits close', async () => {
		const w = mount(TutorMaterialPanel, { props: { action: doc({}) } })
		await w.findAll('button').find((b) => b.text() === 'Close').trigger('click')
		expect(w.emitted('close')).toHaveLength(1)
	})

	it('Escape inside the panel closes it', async () => {
		const w = mount(TutorMaterialPanel, { props: { action: doc({}) } })
		const el = w.find('.tutor-panel').element
		el.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
		expect(w.emitted('close')).toHaveLength(1)
	})
})
