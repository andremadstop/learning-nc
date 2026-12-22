/**
 * The remaining findings of the first outside test round: one introduction with a clear end and a
 * next step that fits the role (12, 14), German texts and pool names that can be told apart (16),
 * and the states of the league in the interface language.
 */
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

vi.hoisted(() => {
	globalThis.t = (_app, text) => text
	globalThis.n = (_app, singular, plural, count, vars = {}) => Object.entries(vars)
		.reduce((acc, [k, v]) => acc.replace(`{${k}}`, v), (count === 1 ? singular : plural).replace('%n', String(count)))
})
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(() => Promise.resolve({ data: {} })) } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))
vi.mock('@nextcloud/l10n', () => ({
	t: (_app, text) => text,
	translate: (_app, text) => text,
	translatePlural: (_app, singular, plural, count) => (count === 1 ? singular : plural),
	getLanguage: () => 'de',
	getCanonicalLocale: () => 'de-DE',
	isRTL: () => false,
}))

import OnboardingRedesign from '../../src/components/OnboardingRedesign.vue'
import OnbHook from '../../src/components/onboarding/OnbHook.vue'
import AnalyticsDashboard from '../../src/components/AnalyticsDashboard.vue'
import LeagueTab from '../../src/components/LeagueTab.vue'
import LeitnerMode from '../../src/components/LeitnerMode.vue'
import { useOnboardingStore } from '../../src/stores/onboardingStore.js'
import { shortenLabel } from '../../src/utils/skillMapRenderer.js'

const read = (path) => readFileSync(resolve(__dirname, '../..', path), 'utf8')

describe('the introduction ends with a next step for the role', () => {
	let store

	beforeEach(() => {
		setActivePinia(createPinia())
		window.localStorage.clear()
		store = useOnboardingStore()
	})

	const step = (props = {}) => OnbHook.computed.nextStep.call({ store, userRole: 'student', replay: false, ...props })
	const view = (imported, props = {}) => OnboardingRedesign.methods.nextView.call({ store, userRole: 'student', replay: false, ...props }, imported)

	it('a learner is told to ask the instructor and stays where they are', () => {
		expect(step().text).toContain('Bitte deine Kursleitung')
		expect(view(false)).toBeNull()
	})

	it('an instructor goes to the courses, an admin to the settings', () => {
		expect(step({ userRole: 'instructor' }).button).toBe('Zu den Kursen')
		expect(view(false, { userRole: 'instructor' })).toBe('courses')
		expect(step({ userRole: 'admin' }).button).toBe('Zu den Einstellungen')
		expect(view(false, { userRole: 'admin' })).toBe('settings')
	})

	it('a chosen starter pool leads to the pools, but only once it is imported', () => {
		store.setStarterPool('aws')
		expect(step({ userRole: 'admin' }).button).toBe('Zu meinem Fragenpool')
		expect(view(true, { userRole: 'admin' })).toBe('pools')
		expect(view(false, { userRole: 'admin' })).toBeNull()
	})

	it('a replay and a skipped introduction lead nowhere', () => {
		expect(step({ replay: true, userRole: 'admin' })).toEqual({ text: '', button: 'Fertig' })
		expect(view(false, { replay: true, userRole: 'admin' })).toBeNull()
		store.skip()
		expect(view(false, { userRole: 'admin' })).toBeNull()
	})

	it('closing it lets the dock read the saved profile, except after a replay', () => {
		const source = read('src/App.vue')
		const body = source.slice(source.indexOf('onOnboardingDone(nextView = null) {'))
		// App.vue pulls in the whole app; run the method itself on a small context
		const done = new Function(`return { ${body.slice(0, body.indexOf('\n    },') + 6)} }`)().onOnboardingDone
		const checkTelosOnboarding = vi.fn()
		const app = (onboardingReplay) => ({ onboardingReplay, mainView: 'dashboard', switchMainView: vi.fn(), $refs: { virtuprof: { checkTelosOnboarding } } })
		done.call(app(true))
		expect(checkTelosOnboarding).not.toHaveBeenCalled()
		const ctx = app(false)
		done.call(ctx, 'courses')
		expect(checkTelosOnboarding).toHaveBeenCalledTimes(1)
		expect(ctx.switchMainView).toHaveBeenCalledWith('courses')
	})

	it('skipping the sample question keeps the profile that was just filled in', () => {
		store.setStep('hook')
		const ctx = { store, replay: false, showSkipConfirm: false, advance: vi.fn() }
		OnboardingRedesign.methods.handleSkip.call(ctx)
		expect(ctx.advance).toHaveBeenCalled()
		expect(ctx.showSkipConfirm).toBe(false)
		expect(store.skipped).toBe(false)
	})
})

describe('texts', () => {
	it('the review interval reads as German', () => {
		const label = (option, lastAnswer = true) => LeitnerMode.methods.fsrsOptionAriaLabel.call({ lastAnswer }, option)
		expect(label({ id: 'good', label: 'Gut', preview: { intervalDays: 6 } })).toBe('Gut — nächste Wiederholung in 6 Tagen')
		expect(label({ id: 'good', label: 'Gut', preview: { intervalDays: 1 } })).toBe('Gut — nächste Wiederholung in 1 Tag')
		expect(label({ id: 'again', label: 'Nochmal', intervalLabel: 'Bald wieder', preview: { intervalDays: 1 } }, false)).toBe('Nochmal — Bald wieder')
	})

	it('the daily missions of the server all have a translated text', () => {
		const keys = [...read('lib/Service/MissionService.php').matchAll(/^ {8}'(daily_\w+)' => \[/gm)].map((m) => m[1])
		expect(keys.length).toBeGreaterThan(0)
		for (const key of keys) {
			expect(AnalyticsDashboard.methods.missionText({ key, name: 'raw', description: 'raw' }).name, key).not.toBe('raw')
		}
		expect(AnalyticsDashboard.methods.missionText({ key: 'new', name: 'raw', description: 'd' })).toEqual({ name: 'raw', description: 'd' })
	})

	it('every state LeagueService sets on a season or a challenge has a label', () => {
		const states = [...read('lib/Service/LeagueService.php').matchAll(/\$(?:season|challenge)->setStatus\(([^;]*)\);/g)]
			.flatMap((m) => [...m[1].matchAll(/'(\w+)'/g)].map((s) => s[1]))
		expect(states).toContain('active')
		for (const state of states) {
			expect(LeagueTab.methods.statusLabel(state), state).not.toBe(state)
		}
	})

	it('similar pool names stay different on the skill map', () => {
		const learn = shortenLabel('Datenschutz am Arbeitsplatz – Lernen')
		const exam = shortenLabel('Datenschutz am Arbeitsplatz – Prüfung')
		expect(learn).not.toBe(exam)
		expect(exam).toMatch(/Prüfung$/)
		expect([...exam].length).toBeLessThanOrEqual(18)
		expect(shortenLabel('Brandschutz')).toBe('Brandschutz')
		expect(shortenLabel(undefined)).toBe('')
	})
})
