/**
 * GitHub #104: the introduction without the "Wer bist du?" step (it looked like a choice of
 * rights and granted none), without the VirtuProf slides when the admin switched the assistant
 * off, and as a replay from the personal settings that leaves the profile and the courses alone.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn(() => Promise.resolve({ data: {} })) },
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/l10n', () => ({ t: (app, text) => text, getLanguage: () => 'de', isRTL: () => false }))

import axios from '@nextcloud/axios'
import OnboardingRedesign from '../../src/components/OnboardingRedesign.vue'
import OnbTour from '../../src/components/onboarding/OnbTour.vue'
import { useOnboardingStore } from '../../src/stores/onboardingStore.js'
import {
	STUDENT_SLIDES,
	STUDENT_SLIDES_FULL,
	INSTRUCTOR_SLIDES_FULL,
	slidesForGamification,
	slidesForVirtuProf,
} from '../../src/utils/onboarding-slides.js'

globalThis.t = (app, text) => text

const mentionsVirtuProf = (slide) => /virtuprof/i.test(`${slide.id} ${slide.titleKey} ${slide.textKey}`)

describe('slidesForVirtuProf (GitHub #104)', () => {
	it('leaves the decks as they are while the assistant is on', () => {
		expect(slidesForVirtuProf(STUDENT_SLIDES, true)).toBe(STUDENT_SLIDES)
		expect(slidesForVirtuProf(STUDENT_SLIDES_FULL)).toBe(STUDENT_SLIDES_FULL)
	})

	it('drops the VirtuProf slide of the full student deck when it is off', () => {
		const slides = slidesForVirtuProf(STUDENT_SLIDES_FULL, false)
		expect(slides.map((s) => s.id)).not.toContain('virtuprof')
		expect(slides).toHaveLength(STUDENT_SLIDES_FULL.length - 1)
		expect(slides.some(mentionsVirtuProf)).toBe(false)
	})

	it('the short student deck keeps three slides and none names VirtuProf, with or without gamification', () => {
		for (const gamification of [true, false]) {
			const slides = slidesForGamification(slidesForVirtuProf(STUDENT_SLIDES, false), gamification)
			expect(slides).toHaveLength(3)
			expect(slides.some(mentionsVirtuProf), `gamification ${gamification}`).toBe(false)
		}
	})

	it('with gamification off the replacement shows its own text without streak and XP', () => {
		const progress = slidesForGamification(slidesForVirtuProf(STUDENT_SLIDES, false), false)
			.find((s) => s.id === 'progress')
		expect(progress.textKey).toBe('slide:student:progress:text:without-gamification')
	})

	it('the instructor settings slide loses its mention of the VirtuProf settings', () => {
		const settings = slidesForVirtuProf(INSTRUCTOR_SLIDES_FULL, false).find((s) => s.id === 'settings')
		expect(settings.textKey).toBe('slide:instructor:settings:text:without-virtuprof')
		expect(settings.titleKey).toBe('slide:instructor:settings:title')
	})
})

describe('OnbTour follows the admin switch (GitHub #104)', () => {
	it('shows no VirtuProf slide to a student when the assistant is off', () => {
		const ctx = { store: { role: 'student' }, gamificationEnabled: true, virtuprofAvailable: false }
		const slides = OnbTour.computed.slides.call(ctx)
		expect(slides.some(mentionsVirtuProf)).toBe(false)
	})
})

describe('OnboardingRedesign without the role step, and as a replay (GitHub #104)', () => {
	let store

	beforeEach(() => {
		setActivePinia(createPinia())
		store = useOnboardingStore()
		window.localStorage.clear()
		axios.post.mockClear()
	})

	afterEach(() => {
		vi.useRealTimers()
	})

	function ctx(props = {}) {
		const c = {
			store,
			replay: false,
			userRole: 'student',
			virtuprofAvailable: true,
			gamificationEnabled: true,
			showSkipConfirm: false,
			transitionDirection: 'next',
			...props,
		}
		c.stepOrder = OnboardingRedesign.computed.stepOrder.call(c)
		c.finalize = vi.fn()
		c.confirmSkip = function() { return OnboardingRedesign.methods.confirmSkip.call(c) }
		return c
	}

	it('goes from the splash straight to the tour; there is no role choice any more', () => {
		const c = ctx()
		expect(c.stepOrder).not.toContain('role')
		store.setStep('splash')
		OnboardingRedesign.methods.advance.call(c)
		expect(store.step).toBe('tour')
	})

	it('takes the tour role from the server', () => {
		const c = ctx({ userRole: 'instructor' })
		OnboardingRedesign.mounted.call(c)
		expect(store.role).toBe('instructor')
	})

	it('moves progress saved on the old role step on to the tour', () => {
		window.localStorage.setItem('learning:onboarding-progress:user', JSON.stringify({ step: 'role', role: 'admin' }))
		const c = ctx({ userRole: 'student' })
		OnboardingRedesign.mounted.call(c)
		expect(store.step).toBe('tour')
		expect(store.role).toBe('student')
	})

	it('starts the tour over when the saved progress belongs to another role deck', () => {
		window.localStorage.setItem('learning:onboarding-progress:user', JSON.stringify({ step: 'tour', role: 'instructor', tourSlideIndex: 7 }))
		OnboardingRedesign.mounted.call(ctx({ userRole: 'student' }))
		expect(store.tourSlideIndex).toBe(0)
	})

	it('keeps the slide position when the role is the same', () => {
		window.localStorage.setItem('learning:onboarding-progress:user', JSON.stringify({ step: 'tour', role: 'student', tourSlideIndex: 2 }))
		OnboardingRedesign.mounted.call(ctx({ userRole: 'student' }))
		expect(store.tourSlideIndex).toBe(2)
	})

	it('a replay starts from the beginning instead of finishing at once', () => {
		store.setStep('done')
		const c = ctx({ replay: true })
		OnboardingRedesign.mounted.call(c)
		expect(store.step).toBe('splash')
		expect(c.finalize).not.toHaveBeenCalled()
	})

	it('a replay asks for no profile and offers no starter pool', () => {
		const c = ctx({ replay: true })
		expect(c.stepOrder).not.toContain('profile')
		expect(c.stepOrder).not.toContain('jumpstart')
		expect(c.stepOrder).toContain('tour')
	})

	it('finishing a replay saves no profile and imports no pool, but acknowledges', async () => {
		vi.useFakeTimers()
		const finalCtx = {
			store: { skipped: false, selectedStarterPoolId: 7, profileChoices: {}, role: 'student' },
			replay: true,
			visible: true,
			getUid: () => 'alice',
			saveTelosProfile: vi.fn(() => Promise.resolve()),
			importStarterPool: vi.fn(() => Promise.resolve()),
			acknowledgeOnboarding: OnboardingRedesign.methods.acknowledgeOnboarding,
			runFinalizeStep: OnboardingRedesign.methods.runFinalizeStep,
			nextView: OnboardingRedesign.methods.nextView,
			$emit: vi.fn(),
		}
		await OnboardingRedesign.methods.finalize.call(finalCtx)
		expect(finalCtx.saveTelosProfile).not.toHaveBeenCalled()
		expect(finalCtx.importStarterPool).not.toHaveBeenCalled()
		expect(axios.post).toHaveBeenCalledWith('/apps/learning/api/settings/personal/onboarding')
	})

	it('skipping a replay needs no confirmation (there is no profile to lose)', () => {
		const c = ctx({ replay: true })
		store.setStep('tour')
		OnboardingRedesign.methods.handleSkip.call(c)
		expect(c.showSkipConfirm).toBe(false)
		expect(store.step).toBe('done')
	})

	it('a first run still asks before skipping', () => {
		const c = ctx()
		store.setStep('tour')
		OnboardingRedesign.methods.handleSkip.call(c)
		expect(c.showSkipConfirm).toBe(true)
		expect(store.step).toBe('tour')
	})
})
