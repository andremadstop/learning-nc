/**
 * The league rendered for real: names come from the server as the viewer may see them, a challenge
 * goes by the row's reference, and no login id is needed anywhere.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'

const { t } = vi.hoisted(() => {
	// Escapes values like @nextcloud/l10n does unless told otherwise.
	const t = (_app, text, vars = {}, _count, options = {}) => Object.entries(vars || {}).reduce(
		(acc, [k, v]) => acc.split(`{${k}}`).join(options.escape === false ? String(v) : String(v).replace(/&/g, '&amp;')),
		String(text),
	)
	globalThis.t = t
	return { t }
})
vi.mock('@nextcloud/l10n', () => ({ translate: t }))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (url, params = {}) => Object.entries(params).reduce((acc, [k, v]) => acc.replace(`{${k}}`, encodeURIComponent(v)), url),
}))
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', emits: ['click'], template: '<button @click="$emit(\'click\')"><slot /></button>' } }))
vi.mock('@nextcloud/vue/components/NcEmptyContent', () => ({ default: { name: 'NcEmptyContent', template: '<div><slot name="description" /></div>' } }))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => ({ default: { name: 'NcLoadingIcon', template: '<span />' } }))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => ({ default: { name: 'NcNoteCard', template: '<div class="note"><slot /></div>' } }))
vi.mock('../../src/components/DuelMode.vue', () => ({ default: { name: 'DuelMode', template: '<div />' } }))

import axios from '@nextcloud/axios'
import LeagueTab from '../../src/components/LeagueTab.vue'

const NOTE = 'In der Liga spielen nur Lernende gegeneinander'

const row = (ref, name, extra = {}) => ({
	participant_ref: ref, display_name: name, is_me: false, rank: 1, played: 0, wins: 0, losses: 0, points: 0, point_difference: 0, pairing_state: 'available', can_challenge: true, ...extra,
})

const overview = () => ({
	season: { id: 3, name: 'Saison 1', status: 'active', pool_name: 'P', cl_pool_name: 'C' },
	standings: [row('102', 'Tom Tester', { is_me: true, pairing_state: 'self', can_challenge: false }), row('103', 'M. M.')],
	incoming_challenges: [{ id: 11, title: 'Liga-Duell', status: 'open', challenger_name: 'B. B.', opponent_name: 'Tom Tester' }],
	outgoing_challenges: [{ id: 12, title: 'Liga-Duell', status: 'open', challenger_name: 'Tom Tester', opponent_name: 'Ann & Co' }],
	cl: {
		status: 'finished',
		champion_name: 'Eva & Co',
		rounds: [{ round_number: 2, title: 'Finale', matches: [{ id: 23, status: 'finished', challenger_name: 'Tom Tester', opponent_name: 'Eva & Co', winner_name: 'Eva & Co' }] }],
	},
	can_create_season: false,
})

const flush = async () => {
	for (let i = 0; i < 3; i++) {
		await new Promise((resolve) => setTimeout(resolve, 0))
		await nextTick()
	}
}

describe('LeagueTab names and references', () => {
	let host, app

	const mountTab = async (props = {}) => {
		app = createApp(LeagueTab, { courseId: 7, ...props })
		app.config.globalProperties.t = t
		app.mount(host)
		await flush()
	}

	beforeEach(() => {
		host = document.createElement('div')
		document.body.appendChild(host)
		axios.get.mockResolvedValue({ data: overview() })
		axios.post.mockResolvedValue({ data: overview() })
	})
	afterEach(() => {
		app.unmount()
		host.remove()
	})

	it('shows the names of the server in table, challenges and Champions League', async () => {
		await mountTab()
		const text = host.textContent
		expect(text).toContain('B. B. challenged you')
		expect(text).toContain('Opponent: Ann & Co')
		expect(text).toContain('Tom Tester vs Eva & Co')
		expect(text).toContain('Winner: Eva & Co')
		expect(text).toContain('Champion: Eva & Co')
		expect(text).not.toContain('undefined')
		expect(host.querySelector('.my-row').textContent).toContain('Tom Tester')
		expect(host.querySelectorAll('.my-row')).toHaveLength(1)
		// the tint alone did not say whose row it is
		expect(host.querySelector('.my-row').textContent).toContain('Du')
		expect(host.querySelectorAll('.my-row__you')).toHaveLength(1)
	})

	it('challenges by the reference of the row', async () => {
		await mountTab()
		const button = [...host.querySelectorAll('.league-table button')].find((b) => b.textContent.trim() === 'Challenge')
		button.click()
		await flush()
		expect(axios.post).toHaveBeenCalledWith('/apps/learning/api/courses/7/leagues/3/challenge/103', {})
	})

	it('explains who plays and who sees which name, before and during a season', async () => {
		axios.get.mockResolvedValue({ data: { season: null } })
		await mountTab({ isInstructor: true })
		expect(host.querySelector('.league-create').textContent).toContain(NOTE)
		app.unmount()
		axios.get.mockResolvedValue({ data: overview() })
		await mountTab()
		expect(host.textContent).toContain(NOTE)
	})

	it('cannot start a season with too few learners and says why', async () => {
		const open = (count) => ({ data: { ...overview(), season: { ...overview().season, status: 'open' }, config: { min_participants: 4 }, participant_count: count } })
		const start = () => [...host.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Start Season')
		axios.get.mockResolvedValue(open(3))
		await mountTab({ isInstructor: true })
		expect(start().disabled).toBe(true)
		expect(host.querySelector('[data-test="league-too-few"]').textContent).toContain('mindestens 4 Lernende. Im Kurs: 3.')
		app.unmount()

		axios.get.mockResolvedValue(open(4))
		await mountTab({ isInstructor: true })
		expect(start().disabled).toBe(false)
		expect(host.querySelector('[data-test="league-too-few"]')).toBeNull()

		// someone leaves the course before the click: no English server text, the note appears
		axios.post.mockRejectedValue({ response: { status: 400, data: { error: 'At least 4 participants are required to start a season' } } })
		axios.get.mockResolvedValue(open(3))
		start().click()
		await flush()
		expect(host.querySelector('.league-error, .note').textContent).toContain('Failed to start season.')
		expect(host.textContent).not.toContain('At least 4')
		expect(start().disabled).toBe(true)
	})

	it('says in the reader\'s language that the course switched the league off', async () => {
		axios.get.mockRejectedValue({ response: { status: 403, data: { error: 'This learning mode is switched off for your course', gate: 'mode' } } })
		await mountTab()
		expect(host.textContent).toContain('Dieser Lernmodus ist in deinem Kurs ausgeschaltet.')
		expect(host.textContent).not.toContain('switched off')
	})
})
