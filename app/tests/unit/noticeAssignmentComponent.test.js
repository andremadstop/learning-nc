/**
 * Course type "notice": NoticeAssignment lists who is assigned (and who left apart), assigns
 * the picked people by account id, removes a direct assignment by member_ref, and shows the
 * server's refusal in words.
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'

vi.mock('@nextcloud/l10n', () => ({ getCanonicalLocale: () => 'de-DE', getLanguage: () => 'de', translate: (_app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text)) }))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url, p = {}) => url.replace(/\{(\w+)\}/g, (_, k) => String(p[k])) }))
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', props: ['disabled'], emits: ['click'], template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>' } }))
vi.mock('@nextcloud/vue/components/NcSelect', () => ({ default: { name: 'NcSelect', props: ['modelValue'], emits: ['update:modelValue', 'search'], template: '<div data-test="select-stub" />' } }))
vi.mock('../../src/services/noticeApi.js', () => ({ fetchNoticeAssignees: vi.fn(), addNoticeAssignees: vi.fn(), removeNoticeAssignee: vi.fn() }))

const api = await import('../../src/services/noticeApi.js')
const NoticeAssignment = (await import('../../src/components/NoticeAssignment.vue')).default

let app = null
let host = null
let vm = null
const changed = []
afterEach(() => {
	app?.unmount()
	host?.remove()
	app = null
	host = null
	changed.length = 0
	vi.clearAllMocks()
})

async function flush() {
	for (let i = 0; i < 6; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

const LIST = {
	published: true,
	sync_error: null,
	groups: [],
	assignees: [
		{ member_ref: 'r1', display_name: 'Lea', assigned_at: 1_772_000_000, left_at: null, via: { direct: true, groups: [] } },
		{ member_ref: 'r2', display_name: 'Tom', assigned_at: 1_772_000_000, left_at: 1_772_500_000, via: { direct: false, groups: [] } },
	],
}

async function mount() {
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp({ render: () => h(NoticeAssignment, { courseId: 42, ref: 'c', onChanged: () => changed.push(1) }) })
	app.config.warnHandler = () => {}
	const root = app.mount(host)
	vm = root.$refs.c
	await flush()
	return (sel) => host.querySelector(`[data-test="${sel}"]`)
}

describe('NoticeAssignment', () => {
	it('lists the people assigned now and keeps who left apart', async () => {
		api.fetchNoticeAssignees.mockResolvedValue(LIST)
		const q = await mount()
		expect(q('notice-assignee-r1')).not.toBeNull()
		expect(q('notice-assignees').textContent).not.toContain('Tom')
		expect(q('notice-assignees-left').textContent).toContain('Ausgeschieden (1)')
	})

	it('assigns the picked account ids and reports what happened', async () => {
		api.fetchNoticeAssignees.mockResolvedValue({ ...LIST, assignees: [] })
		api.addNoticeAssignees.mockResolvedValue({ result: { added: ['lea'], already: [], instructors: ['boss'], not_found: [] }, assignees: LIST })
		const q = await mount()
		expect(q('notice-assignees-empty')).not.toBeNull()
		vm.selected = [{ value: 'lea', type: 'user', label: 'Lea' }]
		await nextTick()
		q('notice-assign-add').click()
		await flush()
		expect(api.addNoticeAssignees).toHaveBeenCalledWith(42, ['lea'])
		expect(q('notice-assign-result').textContent).toContain('Zugewiesen: 1')
		expect(q('notice-assign-result').textContent).toContain('Lehrkräfte des Aushangs werden nicht zugewiesen: 1')
		expect(q('notice-assignee-r1')).not.toBeNull()
		expect(changed).toHaveLength(1)
	})

	it('removes a direct assignment by member_ref', async () => {
		api.fetchNoticeAssignees.mockResolvedValue(LIST)
		api.removeNoticeAssignee.mockResolvedValue({ ...LIST, assignees: [{ ...LIST.assignees[0], left_at: 1_772_600_000 }] })
		const q = await mount()
		q('notice-assignee-remove-r1').click()
		await flush()
		expect(api.removeNoticeAssignee).toHaveBeenCalledWith(42, 'r1')
		expect(q('notice-assignees-empty')).not.toBeNull()
		expect(changed).toHaveLength(1)
	})

	it('shows the refusal in words and a failed list as an error, not as "nobody"', async () => {
		api.fetchNoticeAssignees.mockRejectedValueOnce(new Error('500'))
		const q = await mount()
		expect(q('notice-assignees-load-error')).not.toBeNull()
		expect(q('notice-assignees-empty')).toBeNull()

		api.fetchNoticeAssignees.mockResolvedValue(LIST)
		await vm.load()
		await flush()
		api.removeNoticeAssignee.mockRejectedValue({ response: { status: 409, data: { error: 'assigned_via_group' } } })
		q('notice-assignee-remove-r1').click()
		await flush()
		expect(q('notice-assign-error').textContent).toContain('über eine Gruppe zugewiesen')
		expect(changed).toHaveLength(0)
	})
})

describe('NoticeAssignment dates', () => {
	it('shows "since" in the notice timezone, like the report below it', async () => {
		// 24.12.2026 23:59:59 in New York, already the 25th in the browser's Europe/Berlin
		const at = Date.UTC(2026, 11, 25, 4, 59, 59) / 1000
		api.fetchNoticeAssignees.mockResolvedValue({ ...LIST, timezone: 'America/New_York', assignees: [{ ...LIST.assignees[0], assigned_at: at }] })
		await mount()
		expect(host.querySelector('.notice-assignment__since').textContent).toContain('seit 24.12.2026')
	})
})
