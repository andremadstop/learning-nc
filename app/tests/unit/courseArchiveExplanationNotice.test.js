/**
 * Course type "notice": archiving a notice stops the sync job (NoticeMapper::findSyncableCourseIds
 * skips archived courses), so the explanation says so for a notice and only for a notice.
 */
import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h } from 'vue'

const CourseArchiveExplanation = (await import('../../src/components/CourseArchiveExplanation.vue')).default

let app = null
let host = null
afterEach(() => {
	app?.unmount()
	host?.remove()
	app = null
	host = null
})

function mount(props) {
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp({ render: () => h(CourseArchiveExplanation, props) })
	app.config.warnHandler = () => {}
	app.config.globalProperties.t = (_app, text) => text // the app's global translate mixin
	app.mount(host)
	return host.querySelector('[data-test="course-archive-notice-sync"]')
}

describe('CourseArchiveExplanation for a notice', () => {
	it('says that groups and files are no longer synced', () => {
		expect(mount({ isNotice: true }).textContent).toContain('nicht mehr abgeglichen')
	})

	it('says nothing of it for any other course', () => {
		expect(mount({})).toBeNull()
	})
})
