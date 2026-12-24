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
vi.mock('../../src/services/noticeApi.js', () => ({ fetchNoticeAssignees: vi.fn(), addNoticeAssignees: vi.fn(), removeNoticeAssignee: vi.fn(), unlinkNoticeGroup: vi.fn(), syncNotice: vi.fn() }))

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

	it('marks who still has no access until a sync gave it', async () => {
		const waiting = { ...LIST, assignees: [{ ...LIST.assignees[0], access_pending: true }, LIST.assignees[1]] }
		api.fetchNoticeAssignees.mockResolvedValue(waiting)
		api.syncNotice.mockResolvedValue({ result: { opened: 0, closed: 0, versions: 0 }, assignees: LIST })
		const q = await mount()
		expect(q('notice-pending-access').textContent).toContain('noch ohne Zugang: 1')
		expect(q('notice-assignee-pending-r1')).not.toBeNull()
		q('notice-sync-now').click()
		await flush()
		expect(q('notice-pending-access')).toBeNull()
		expect(q('notice-assignee-pending-r1')).toBeNull()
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
		expect(api.addNoticeAssignees).toHaveBeenCalledWith(42, ['lea'], [])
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

describe('NoticeAssignment groups', () => {
	const GROUPS = {
		...LIST,
		groups: [
			{ group_id: 'staff', display_name: 'Belegschaft', available: true, member_count: 12, missing_since: null },
			{ group_id: 'old', display_name: 'old', available: false, member_count: null, missing_since: 1_772_000_000 },
		],
		assignees: [
			{ member_ref: 'r1', display_name: 'Lea', assigned_at: 1_772_000_000, left_at: null, via: { direct: false, groups: ['staff'] } },
			{ member_ref: 'r3', display_name: 'Ida', assigned_at: 1_772_000_000, left_at: null, via: { direct: true, groups: ['staff'] } },
			{ member_ref: 'r2', display_name: 'Tom', assigned_at: 1_772_000_000, left_at: 1_772_500_000, left_reason: 'group_left', via: { direct: false, groups: [] } },
		],
	}

	it('names the group instead of offering to remove someone assigned only through it', async () => {
		api.fetchNoticeAssignees.mockResolvedValue(GROUPS)
		const q = await mount()
		expect(q('notice-assignee-via-r1').textContent).toContain('über Gruppe Belegschaft')
		expect(q('notice-assignee-remove-r1')).toBeNull()
		expect(q('notice-assignee-via-r3').textContent).toContain('direkt und über Gruppe Belegschaft')
		expect(q('notice-assignee-remove-r3')).not.toBeNull()
		expect(q('notice-assignees-left').textContent).toContain('hat die Gruppe verlassen')
	})

	it('shows the linked groups as chips, one that does not answer marked', async () => {
		api.fetchNoticeAssignees.mockResolvedValue(GROUPS)
		const q = await mount()
		expect(q('notice-group-staff').textContent).toContain('12 Mitglieder')
		expect(q('notice-group-old').textContent).toContain('nicht erreichbar seit')
	})

	it('links picked groups with their ids', async () => {
		api.fetchNoticeAssignees.mockResolvedValue(GROUPS)
		api.addNoticeAssignees.mockResolvedValue({ result: { added: [], groups_linked: [{ group_id: 'board', display_name: 'Vorstand' }], group_members_added: 3 }, assignees: GROUPS })
		const q = await mount()
		vm.selected = [{ value: 'board', type: 'group', label: 'Gruppe: Vorstand' }, { value: 'lea', type: 'user', label: 'Lea' }]
		await nextTick()
		q('notice-assign-add').click()
		await flush()
		expect(api.addNoticeAssignees).toHaveBeenCalledWith(42, ['lea'], ['board'])
		expect(q('notice-assign-result').textContent).toContain('Gruppe zugewiesen: Vorstand')
		expect(q('notice-assign-result').textContent).toContain('Über Gruppen zugewiesen: 3')
	})

	it('unlinks a group only after the confirmation', async () => {
		api.fetchNoticeAssignees.mockResolvedValue(GROUPS)
		api.unlinkNoticeGroup.mockResolvedValue({ ...GROUPS, groups: [] })
		const q = await mount()
		const original = window.confirm
		window.confirm = vi.fn().mockReturnValueOnce(false).mockReturnValueOnce(true)
		q('notice-group-unlink-staff').click()
		await flush()
		expect(api.unlinkNoticeGroup).not.toHaveBeenCalled()
		q('notice-group-unlink-staff').click()
		await flush()
		expect(api.unlinkNoticeGroup).toHaveBeenCalledWith(42, 'staff')
		expect(q('notice-groups')).toBeNull()
		expect(changed).toHaveLength(1)
		window.confirm = original
	})

	it('shows an unlink that waits for the sync, without a second unlink button', async () => {
		api.fetchNoticeAssignees.mockResolvedValue({ ...GROUPS, groups: GROUPS.groups.map((g) => (g.group_id === 'staff' ? { ...g, unlink_pending: true } : g)) })
		const q = await mount()
		expect(q('notice-group-pending-staff').textContent).toContain('wird gelöst, sobald der Abgleich wieder läuft')
		expect(q('notice-group-unlink-staff')).toBeNull()
	})

	it('shows the stopped sync as a banner and syncs on request', async () => {
		api.fetchNoticeAssignees.mockResolvedValue({ ...GROUPS, sync_error: 'group_too_large', max_group_members: 5000 })
		api.syncNotice.mockResolvedValue({ result: { opened: 2, closed: 1, versions: 0 }, assignees: GROUPS })
		const q = await mount()
		expect(q('notice-sync-error').textContent).toContain('mehr als 5000 Mitglieder')
		q('notice-sync-now').click()
		await flush()
		expect(api.syncNotice).toHaveBeenCalledWith(42)
		expect(q('notice-sync-error')).toBeNull()
		expect(q('notice-assign-result').textContent).toContain('2 neu zugewiesen, 1 ausgeschieden')
	})
})
