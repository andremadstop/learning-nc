/**
 * Tester findings 210 and 211: a started campaign can be continued with its saved state, and a
 * running coop session is entered again after a reload.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp } from 'vue'

vi.mock('@nextcloud/axios', () => ({ default: { post: vi.fn(), get: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/l10n', () => ({
	translate: (_app, str) => str,
	t: (_app, str) => str,
	getLanguage: () => 'de',
	isRTL: () => false,
}))
const { stub } = vi.hoisted(() => ({
	stub: (name) => ({ default: { name, template: '<div><slot /></div>' } }),
}))
vi.mock('@nextcloud/vue/components/NcEmptyContent', () => stub('NcEmptyContent'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => stub('NcNoteCard'))

globalThis.t = (_app, str) => str

import axios from '@nextcloud/axios'
import AbenteuerMode from '../../src/components/AbenteuerMode.vue'

const API = '/apps/learning/api/story/campaigns'
const COOP = '/apps/learning/api/v1/coop/sessions'
const now = () => Math.floor(Date.now() / 1000)

// Shape of CampaignGraphService::serializeState(): state_bag, not stateBag
const savedScene = (timer = null) => ({
	state: {
		campaign_id: 'g1',
		graph_position: 'n4',
		character_class: 'security',
		status: 'in_progress',
		act_number: 2,
		score: 40,
		state_bag: { flags: { door_open: true }, items: ['usb_key'], reputation: { it: 3 } },
	},
	scene: { id: 'n4', type: 'story', title: 'Serverraum', narrative: 'Weiter hier.' },
	available_edges: [{ id: 'e4', label: 'Weiter' }],
	timer,
})

let routes
let mounted

async function mountMode(props = {}) {
	const el = document.createElement('div')
	document.body.appendChild(el)
	const app = createApp(AbenteuerMode, props)
	app.config.globalProperties.t = (_app, str) => str
	const vm = app.mount(el)
	mounted = () => { app.unmount(); el.remove() }
	await vi.waitFor(() => expect(vm.campaigns).toHaveLength(1))
	await vi.waitFor(() => expect(axios.get.mock.calls.length).toBeGreaterThanOrEqual(2))
	await new Promise(resolve => setTimeout(resolve, 0))
	return { vm, el }
}

const button = (el, text) => [...el.querySelectorAll('button')].find(b => b.textContent.trim() === text)

beforeEach(() => {
	vi.clearAllMocks()
	localStorage.clear()
	window.matchMedia = () => ({ matches: true, addEventListener() {}, removeEventListener() {} })
	globalThis.OC = { getCurrentUser: () => ({ uid: 'anna' }) }
	routes = {
		[API]: [{ id: 'g1', title: 'Der Ausfall', graph_mode: true }],
		'/apps/learning/api/story/progress': [{ campaign_id: 'g1', status: 'in_progress', completed_before: false, is_graph: true }],
		[`${API}/g1/graph-scene`]: savedScene(),
	}
	axios.get.mockImplementation((url) => {
		const key = Object.keys(routes).find(route => url === route) || (url.endsWith('/progress') && '/apps/learning/api/story/progress')
		const data = routes[key]
		if (data instanceof Error) return Promise.reject(data)
		return data === undefined ? Promise.reject(new Error('no route ' + url)) : Promise.resolve({ data })
	})
})

afterEach(() => {
	mounted?.()
	mounted = null
	delete globalThis.OC
})

describe('continuing a started campaign (tester finding 210)', () => {
	it('offers Fortsetzen first and loads scene, character and collected state', async () => {
		const { vm, el } = await mountMode()
		vm.selectCampaign(vm.campaigns[0])
		await vm.$nextTick()
		expect([...el.querySelectorAll('.ab-resume-actions button')].map(b => b.textContent.trim()))
			.toEqual(['Fortsetzen', 'Neu beginnen', 'Coop starten'])
		expect(el.textContent).toContain('Wenn du die Kampagne neu startest, geht dieser Stand verloren.')

		button(el, 'Fortsetzen').click()
		await vi.waitFor(() => expect(vm.phase).toBe('scene'))

		expect(vm.currentGraphNode.id).toBe('n4')
		expect(vm.selectedCharacter.id).toBe('security')
		expect(vm.currentScore).toBe(40)
		expect(vm.stateBag.items).toEqual(['usb_key'])
		expect(vm.stateBag.reputation).toEqual({ it: 3 })
		expect(axios.post).not.toHaveBeenCalled()
	})

	it('Neu beginnen leads to the usual start', async () => {
		const { vm, el } = await mountMode()
		vm.selectCampaign(vm.campaigns[0])
		await vm.$nextTick()
		button(el, 'Neu beginnen').click()
		expect(vm.phase).toBe('intro')
		expect(axios.post).not.toHaveBeenCalled()
	})

	it('starting after a coop session asks before it replaces the solo state', async () => {
		axios.post.mockResolvedValue({ data: savedScene() })
		const { vm, el } = await mountMode()
		vm.selectCampaign(vm.campaigns[0])
		vm.coopMode = true
		for (const leave of [() => vm.handleCoopLeave(), () => vm.restartCampaign()]) {
			vm.coopMode = true
			await leave()
			expect(vm.phase).toBe('character-select')
			vm.selectedCharacter = vm.characters[0]
			await vm.startCampaign()
			expect(vm.phase).toBe('resume')
			expect(axios.post).not.toHaveBeenCalled()
		}
		await vm.$nextTick()
		button(el, 'Neu beginnen').click()
		await vm.startCampaign()
		expect(axios.post.mock.calls[0][0]).toBe(`${API}/g1/graph-start`)
	})

	it('a state that cannot be loaded says so and is not replaced', async () => {
		routes[`${API}/g1/graph-scene`] = new Error('offline')
		const { vm, el } = await mountMode()
		vm.selectCampaign(vm.campaigns[0])
		await vm.resumeCampaign()
		await vm.$nextTick()
		expect(vm.phase).toBe('resume')
		expect(el.querySelector('[role="alert"]').textContent).toContain('Dein Stand konnte nicht geladen werden.')
		expect(axios.post).not.toHaveBeenCalled()
	})

	it('a new campaign, a finished one and a coop start go straight to the intro', async () => {
		const { vm } = await mountMode()
		for (const progress of ['not_started', 'completed']) {
			vm.selectCampaign({ ...vm.campaigns[0], progress })
			expect(vm.phase).toBe('intro')
		}
		mounted()
		const coop = await mountMode({ initialCoopMode: true })
		coop.vm.selectCampaign(coop.vm.campaigns[0])
		expect(coop.vm.phase).toBe('intro')
	})

	it('a limit that ran out just before the reload is over, not lifted', async () => {
		routes[`${API}/g1/graph-scene`] = savedScene({ seconds: 60, deadline_at: now() - 5, expired: true })
		const { vm } = await mountMode()
		vm.selectCampaign(vm.campaigns[0])
		await vm.resumeCampaign()
		await vi.waitFor(() => expect(vm.timerExpired).toBe(true))
	})

	it('after Beenden the list offers the state at once, even if its progress cannot be reloaded', async () => {
		routes['/apps/learning/api/story/progress'] = []
		const { vm } = await mountMode()
		expect(vm.campaigns[0].progress).toBe('not_started')
		vm.selectCampaign(vm.campaigns[0])
		vm.isGraphMode = true
		vm.phase = 'scene'
		await vm.$nextTick()
		routes['/apps/learning/api/story/progress'] = new Error('offline')
		vm.abortCampaign()
		expect(vm.campaigns[0].progress).toBe('in_progress')
		await new Promise(resolve => setTimeout(resolve, 5))
		expect(vm.campaigns[0].progress).toBe('in_progress')
	})

	it('a finished campaign played again stays marked as finished', async () => {
		routes['/apps/learning/api/story/progress'] = [{ campaign_id: 'g1', status: 'in_progress', completed_before: true, is_graph: true }]
		const { el } = await mountMode()
		expect([...el.querySelectorAll('.ab-prog-badge')].map(b => b.textContent.trim())).toEqual(['✓ Abgeschlossen', 'In Arbeit'])
	})
})

describe('coming back to a coop session (tester finding 211)', () => {
	const players = [
		{ user_id: 'anna', display_name: 'Anna', character_id: 'architect', is_host: false, is_ready: true },
		{ user_id: 'ben', display_name: 'Ben', character_id: 'helpdesk', is_host: true, is_ready: true },
	]
	const session = (status) => ({ id: 9, code: 'ABCD1234', status, campaign_id: 'g1', poll_interval_ms: 60000 })
	const statePayload = (timer = null) => ({
		session: session('playing'),
		players,
		votes: {},
		shared_state: {},
		scene: { node: { id: 'n2', title: 'Szene 2', narrative: 'x', type: 'story' }, timer },
		available_edges: [{ id: 'e1', label: 'A' }],
	})
	const save = (uid = 'anna') => localStorage.setItem(`learning_coop_session_${uid}`, JSON.stringify({ id: 9, code: 'ABCD1234' }))

	it('a reload leads back into the running story with the own character', async () => {
		save()
		routes[`${COOP}/9/lobby`] = { session: session('playing'), players, lobby: {} }
		routes[`${COOP}/9/state`] = statePayload()
		const { vm } = await mountMode()
		await vi.waitFor(() => expect(vm.phase).toBe('scene'))
		expect(vm.coopMode).toBe(true)
		expect(vm.selectedCharacter.id).toBe('architect')
		expect(vm.selectedCampaign.id).toBe('g1')
		vm.stopCoopPolling()
	})

	it('another account in the same browser is not led into it', async () => {
		save('ben')
		const { vm } = await mountMode()
		expect(vm.phase).toBe('campaign-select')
		expect(axios.get.mock.calls.some(([url]) => url.startsWith(COOP))).toBe(false)
	})

	it('a session that is over or gone is forgotten', async () => {
		save()
		routes[`${COOP}/9/lobby`] = { session: session('aborted'), players, lobby: {} }
		await mountMode()
		await vi.waitFor(() => expect(localStorage.getItem('learning_coop_session_anna')).toBeNull())
		mounted()

		save()
		routes[`${COOP}/9/lobby`] = Object.assign(new Error('404'), { response: { status: 404, data: { error: 'Not found' } } })
		const { vm } = await mountMode()
		await vi.waitFor(() => expect(localStorage.getItem('learning_coop_session_anna')).toBeNull())
		expect(vm.phase).toBe('campaign-select')
	})

	it('Beitreten remembers the session, leaving forgets it', async () => {
		axios.post.mockResolvedValue({ data: statePayload() })
		routes[`${COOP}/9/state`] = statePayload()
		const { vm } = await mountMode()
		vm.selectedCharacter = vm.characters.find(char => char.id === 'helpdesk')
		await vm.handleCoopJoin('ABCD1234')
		expect(vm.phase).toBe('scene')
		expect(vm.selectedCharacter.id).toBe('architect')
		expect(JSON.parse(localStorage.getItem('learning_coop_session_anna'))).toEqual({ id: 9, code: 'ABCD1234' })
		await vm.handleCoopLeave()
		expect(localStorage.getItem('learning_coop_session_anna')).toBeNull()
		expect(vm.coopJoinCode).toBe('ABCD1234')
	})

	it('coming back after the limit still votes, and the polls do not cancel that vote', async () => {
		const { vm } = await mountMode()
		vi.useFakeTimers()
		try {
			vm.coopMode = true
			const vote = vi.spyOn(axios, 'post').mockResolvedValue({ data: statePayload() })
			const expired = statePayload({ seconds: 60, deadline_at: now() - 400, expired: true })
			vm.applyCoopStatePayload(expired)
			await vi.advanceTimersByTimeAsync(1500)
			vm.applyCoopStatePayload(expired)
			await vi.advanceTimersByTimeAsync(600)
			expect(vote.mock.calls.filter(([url]) => url.endsWith('/9/vote'))).toHaveLength(1)
			vm.stopCoopPolling()

			// Whoever has voted keeps the own vote
			vote.mockClear()
			vm.applyCoopStatePayload({ ...expired, votes: { player_votes: { anna: 'e1' } } })
			await vi.advanceTimersByTimeAsync(3000)
			expect(vote).not.toHaveBeenCalled()
		} finally {
			vi.useRealTimers()
		}
	})
})
