import { describe, expect, it, vi } from 'vitest'

// VirtuProfFullscreen and VirtuProfBubble list a bare `t` in their methods and rely on the
// global Nextcloud provides at runtime. ES imports are hoisted, so assigning globalThis.t below
// the import statement is too late — the module graph is evaluated first.
vi.hoisted(() => {
	globalThis.t = (app, text) => text
	globalThis.n = (app, singular, plural, count) => (count === 1 ? singular : plural)
})

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn(() => Promise.resolve({ data: {} })) },
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
// VirtuProf pulls in VirtuProfBubble, which imports `translate` — a bare { t } mock makes the
// import itself explode before any test runs.
vi.mock('@nextcloud/l10n', () => ({
	t: (app, text) => text,
	translate: (app, text) => text,
	translatePlural: (app, singular, plural, count) => (count === 1 ? singular : plural),
	getLanguage: () => 'de',
	getCanonicalLocale: () => 'de-DE',
	isRTL: () => false,
}))

import axios from '@nextcloud/axios'
import VirtuProf from '../../src/components/VirtuProf.vue'


/**
 * Codeberg #5 — "the help wizard appears again after updates or restarts".
 *
 * checkTelosOnboarding() read `onboarding_declined` from GET /api/profile/telos/status.
 * That endpoint only ever returns `onboarding_completed` (TelosController::getStatus), so the
 * key was always undefined -> falsy -> showWelcomeStep() ran on every single load, no matter
 * how often the user had declined. The value itself was persisted correctly, just delivered by
 * a different endpoint (/api/virtuprof/state) and already present on the component: loadState()
 * is awaited before checkTelosOnboarding(), and applyVirtuProfState() assigns it.
 *
 * The assistant no longer opens a tour of its own at all; the wizard is the one introduction.
 */
function makeContext(overrides = {}) {
	return {
		userRole: 'student',
		enabled: true,
		onboardingDeclined: false,
		telosProfileLoaded: false,
		telosSaved: false,
		telosForm: {},
		...overrides,
	}
}

describe('VirtuProf.checkTelosOnboarding', () => {
	it('does not ask the server when the user already declined', async () => {
		const ctx = makeContext({ onboardingDeclined: true })

		await VirtuProf.methods.checkTelosOnboarding.call(ctx)

		expect(axios.get).not.toHaveBeenCalled()
	})

	// It used to open a second tour right behind the wizard, and again on every load after the
	// wizard had been skipped. The profile is offered by the dock and the help menu instead.
	it('opens nothing by itself for a user without a profile, but knows that it is missing', async () => {
		axios.get.mockResolvedValueOnce({ data: { onboarding_completed: false } })
		const ctx = makeContext({ visible: false, helpView: null, telosOnboardingActive: false })

		await VirtuProf.methods.checkTelosOnboarding.call(ctx)

		expect(ctx.visible).toBe(false)
		expect(ctx.helpView).toBeNull()
		expect(VirtuProf.components.OnboardingIntro).toBeUndefined()
		expect(VirtuProf.computed.isBasicMode.call(ctx)).toBe(true)
	})

	it('still counts as loaded so the assistant knows it runs without a profile', async () => {
		// isBasicMode() is `telosProfileLoaded && !telosSaved && !telosOnboardingActive`. Returning
		// early without setting the flag would leave a user who declined stuck in a permanent
		// not-loaded state — and the project's onboarding philosophy is explicit that opting out
		// must mean clearly reduced features, not silently hidden ones.
		const ctx = makeContext({ onboardingDeclined: true })

		await VirtuProf.methods.checkTelosOnboarding.call(ctx)

		expect(ctx.telosProfileLoaded).toBe(true)
	})

	it('does not even ask the server when the user declined', async () => {
		axios.get.mockClear()
		const ctx = makeContext({ onboardingDeclined: true })

		await VirtuProf.methods.checkTelosOnboarding.call(ctx)

		expect(axios.get).not.toHaveBeenCalled()
	})
})
