import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.hoisted(() => {
	globalThis.t = (app, text) => text
})
vi.mock('@nextcloud/l10n', () => ({
	t: (app, text, vars) => (vars ? text.replace(/\{(\w+)\}/g, (_, k) => String(vars[k])) : text),
	n: (app, s, p, c) => (c === 1 ? s : p).replace('%n', String(c)),
	getLanguage: () => 'en',
	getCanonicalLocale: () => 'en-US',
	isRTL: () => false,
}))
const { stub } = vi.hoisted(() => ({
	stub: (name, template, extra = {}) => ({ default: { name, template, ...extra } }),
}))
vi.mock('@nextcloud/vue/components/NcButton', () => stub('NcButton', '<button type="button" :disabled="disabled"><slot /></button>', { props: ['disabled', 'variant'] }))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => stub('NcNoteCard', '<div class="note"><slot /></div>', { props: ['type'] }))
vi.mock('@nextcloud/vue/components/NcSelect', () => stub('NcSelect',
	'<select class="select-stub" :id="inputId" @change="$emit(\'update:modelValue\', options[$event.target.selectedIndex])"><option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}</option></select>',
	{ props: ['inputId', 'options', 'modelValue'], emits: ['update:modelValue'] }))
vi.mock('../../src/services/TutorProfileService.js', () => ({
	getProfile: vi.fn(), setPreference: vi.fn(), confirmPreference: vi.fn(), rejectPreference: vi.fn(),
	deletePreference: vi.fn(), deleteMisconception: vi.fn(), deleteAll: vi.fn(),
}))
vi.mock('../../src/services/TutorService.js', async () => {
	const actual = await vi.importActual('../../src/services/TutorService.js')
	return { ...actual, getState: vi.fn() }
})

import { mount, flush } from './helpers/mountLite.js'
import * as profile from '../../src/services/TutorProfileService.js'
import { getState } from '../../src/services/TutorService.js'
import TutorLearnerProfile from '../../src/components/tutor/TutorLearnerProfile.vue'

const VALUES = {
	explain_style: ['analogy', 'example', 'steps'], pace: ['slow', 'normal', 'fast'],
	brevity: ['short', 'normal', 'detailed'], language: ['plain', 'technical'], goal_hint: null,
}
const row = (extra) => ({
	id: 1, course_id: 0, course_name: null, key: 'pace', value: 'slow', status: 'applied', source: 'learner',
	evidence: [], session_count: 0, created_at: 1, updated_at: 1, applied_at: 1, ...extra,
})
const data = (preferences = [], misconceptions = []) => ({ preferences, misconceptions, values: VALUES })
const button = (w, text) => w.findAll('button').find((b) => b.text() === text)

async function mountWith(profileData, state = { available: true, courses: [{ id: 7, name: 'LPIC' }] }) {
	getState.mockResolvedValue(state)
	profile.getProfile.mockResolvedValue(profileData)
	const w = mount(TutorLearnerProfile)
	await flush()
	return w
}

beforeEach(() => {
	Object.values(profile).forEach((f) => f.mockReset?.())
	profile.getProfile.mockResolvedValue(data())
	for (const f of ['setPreference', 'confirmPreference', 'rejectPreference', 'deletePreference', 'deleteMisconception', 'deleteAll']) {
		profile[f].mockResolvedValue({})
	}
})

describe('TutorLearnerProfile', () => {
	it('renders applied, suggested, rejected and misconception rows', async () => {
		const w = await mountWith(data([
			row({ id: 1 }),
			row({ id: 2, key: 'explain_style', value: 'analogy', source: 'tutor', course_id: 7, course_name: 'LPIC' }),
			row({ id: 3, key: 'brevity', value: 'short', status: 'suggested', source: 'tutor', evidence: [{ text: 'keep it short', at: 5 }] }),
			row({ id: 4, key: 'language', value: 'plain', status: 'rejected', source: 'tutor' }),
		], [{ id: 9, concept: 'Subnetting', seen_count: 3, last_seen: 1700000000, note: 'mixes up masks' }]))
		expect(w.find('[data-pref-id="1"]').text()).toContain('Pace: Slow')
		expect(w.find('[data-pref-id="1"]').text()).toContain('Set by you')
		expect(w.find('[data-pref-id="2"]').text()).toContain('LPIC')
		expect(w.find('[data-pref-id="2"]').text()).toContain('Applied after 3 sessions')
		expect(w.find('[data-pref-id="3"]').text()).toContain('keep it short')
		expect(w.find('[data-pref-id="4"]').text()).toContain('Plain words')
		expect(w.find('[data-miscon-id="9"]').text()).toContain('Subnetting')
		expect(w.find('[data-miscon-id="9"]').text()).toContain('seen 3 times')
		expect(w.find('[data-miscon-id="9"]').text()).toContain('mixes up masks')
		expect(w.text()).toContain('Course leads never see this.')
		expect(w.text()).toContain('Your mastery is calculated from your answers and is not stored here.')
	})

	it('Reject only for tutor-applied rows', async () => {
		const w = await mountWith(data([row({ id: 1 }), row({ id: 2, source: 'tutor' })]))
		expect(w.find('[data-pref-id="1"]').findAll('button').map((b) => b.text())).not.toContain('Reject')
		expect(w.find('[data-pref-id="2"]').findAll('button').map((b) => b.text())).toContain('Reject')
	})

	it('Confirm, Reject and Delete call the right endpoint and reload', async () => {
		const w = await mountWith(data([row({ id: 3, status: 'suggested', source: 'tutor' })]))
		await button(w.find('[data-pref-id="3"]'), 'Confirm').trigger('click')
		expect(profile.confirmPreference).toHaveBeenCalledWith(3)
		await button(w.find('[data-pref-id="3"]'), 'Reject').trigger('click')
		expect(profile.rejectPreference).toHaveBeenCalledWith(3)
		await button(w.find('[data-pref-id="3"]'), 'Delete').trigger('click')
		expect(profile.deletePreference).toHaveBeenCalledWith(3)
		expect(profile.getProfile).toHaveBeenCalledTimes(4)
	})

	it('removes a rejected row and a misconception', async () => {
		const w = await mountWith(data([row({ id: 4, status: 'rejected', source: 'tutor' })], [{ id: 9, concept: 'X', seen_count: 1, last_seen: 1 }]))
		await button(w.find('[data-pref-id="4"]'), 'Remove').trigger('click')
		expect(profile.deletePreference).toHaveBeenCalledWith(4)
		await button(w.find('[data-miscon-id="9"]'), 'Delete').trigger('click')
		expect(profile.deleteMisconception).toHaveBeenCalledWith(9)
	})

	it('delete-all asks first and deletes only after the confirmation', async () => {
		const w = await mountWith(data([row()]))
		await button(w, 'Delete everything the tutor knows about me').trigger('click')
		expect(profile.deleteAll).not.toHaveBeenCalled()
		expect(w.text()).toContain('It cannot be undone.')
		await button(w, 'Cancel').trigger('click')
		expect(profile.deleteAll).not.toHaveBeenCalled()
		await button(w, 'Delete everything the tutor knows about me').trigger('click')
		await button(w, 'Yes, delete everything').trigger('click')
		expect(profile.deleteAll).toHaveBeenCalledTimes(1)
	})

	it('shows evidence literally, never as markup', async () => {
		const evil = '<img src=x onerror=alert(1)>'
		const w = await mountWith(data([row({ id: 3, status: 'suggested', source: 'tutor', evidence: [{ text: evil, at: 1 }] })]))
		expect(w.find('img').exists()).toBe(false)
		expect(w.find('.tutor-profile__evidence').text()).toBe(evil)
	})

	it('is hidden when the tutor is unavailable and nothing is stored', async () => {
		const w = await mountWith(data(), { available: false, reason: 'disabled', courses: [] })
		expect(w.find('.tutor-profile').exists()).toBe(false)
		expect(w.emitted('visible').at(-1)).toEqual([false])
	})

	it('is shown for stored data even when the tutor is unavailable, and when consent is missing', async () => {
		const stored = await mountWith(data([row()]), { available: false, reason: 'disabled', courses: [] })
		expect(stored.find('.tutor-profile').exists()).toBe(true)
		expect(stored.emitted('visible').at(-1)).toEqual([true])
		const consent = await mountWith(data(), { available: false, reason: 'consent_required', courses: [] })
		expect(consent.find('.tutor-profile').exists()).toBe(true)
	})

	it('changes an enum value through a select and a goal note through a 120 character input', async () => {
		const w = await mountWith(data([row({ id: 1 }), row({ id: 2, key: 'goal_hint', value: 'pass LPIC' })]))
		await button(w.find('[data-pref-id="1"]'), 'Change').trigger('click')
		expect(w.find('[data-pref-id="1"] select').exists()).toBe(true)
		await button(w.find('[data-pref-id="2"]'), 'Change').trigger('click')
		const input = w.find('[data-pref-id="2"] input')
		expect(input.attributes('maxlength')).toBe('120')
		await input.setValue('pass LPIC 2')
		await button(w.find('[data-pref-id="2"]'), 'Save').trigger('click')
		expect(profile.setPreference).toHaveBeenCalledWith({ key: 'goal_hint', value: 'pass LPIC 2', courseId: 0 })
	})

	it('adds a preference with scope, and shows the 422 message', async () => {
		const w = await mountWith(data())
		const selects = w.findAll('.tutor-profile__add select')
		expect(selects.length).toBe(3)
		selects[1].element.selectedIndex = 2
		await selects[1].trigger('change')
		selects[2].element.selectedIndex = 1
		await selects[2].trigger('change')
		await button(w, 'Add').trigger('click')
		expect(profile.setPreference).toHaveBeenCalledWith({ key: 'explain_style', value: 'steps', courseId: 7 })
		profile.setPreference.mockRejectedValueOnce(Object.assign(new Error('x'), { response: { status: 422, data: { error: 'value_not_allowed' } } }))
		await button(w, 'Add').trigger('click')
		expect(w.text()).toContain('Please leave out health or personal traits.')
	})

	it('offers the text input for goal_hint in the add form', async () => {
		const w = await mountWith(data())
		const keySelect = w.find('#tutor-profile-add-key')
		keySelect.element.selectedIndex = 4
		await keySelect.trigger('change')
		const input = w.find('#tutor-profile-add-text')
		expect(input.attributes('maxlength')).toBe('120')
	})
})
