/**
 * S18: the AI tutor end to end, in a real browser, on a phone (390 px) and on a desktop.
 *
 * Run with tests/e2e/tutor.config.cjs against a throwaway instance (header of that file). The
 * instance is the one of `GAMIFICATION=on scripts/persona-sweep/run.sh up`: AI switched on with an
 * Ollama connection that nothing answers (127.0.0.1:9), so NO LLM, NO API key and NO network is
 * involved. That is enough because every step this spec drives is deterministic server logic:
 * state, session start, next_card, check_answer (recall -> options -> check), self-assess, end.
 * Only free-chat turns (`/turn`), the optional closing sentence of the summary and machine
 * translation need a model; they are NOT covered here (the summary falls back to its template).
 *
 * The spec brings its own data: an instructor creates one course per viewport with a pool of one
 * single-choice question (long enough for the recall format) and one open question (self-assessment).
 * Each viewport uses its own learner and course, so the second run does not meet cards the first
 * one already scheduled. Consent is given through the real dialog.
 *
 * Skipped on purpose: "Show original" for machine-translated cards (needs a model to translate),
 * the push-to-talk voice path (needs a microphone).
 */
const { test, expect } = require('@playwright/test')
const fs = require('fs')
const path = require('path')

const STATE_FILE = process.env.PERSONA_STATE
if (!STATE_FILE) throw new Error('tutor.spec.js needs PERSONA_STATE (path of the instance.env of persona-sweep/run.sh up)')
const state = {}
for (const line of fs.readFileSync(STATE_FILE, 'utf8').split('\n')) {
	const m = line.match(/^([A-Z_]+)='(.*)'$/)
	if (m) state[m[1]] = m[2]
}
const SHOTS = path.join(path.dirname(STATE_FILE), 'tutor-shots')
fs.mkdirSync(SHOTS, { recursive: true })

const BASE = state.URL
const APP = `${BASE}/index.php/apps/learning`
const API = `${APP}/api`
const PASSWORDS = { admin: state.ADMIN_PASS, instructor: state.INSTRUCTOR_PASS, learner1: state.LEARNER_PASS, learner2: state.LEARNER_PASS, learner3: state.LEARNER_PASS }
const SINGLE_TEXT = 'A smoke detector in the stairwell sounds while you are alone on the floor. What is the right first step?'
const OPEN_TEXT = 'Explain in your own words why the lift must not be used during a fire evacuation.'

/** A call to the app's API as `user` (basic auth, like persona-sweep/seed.mjs). */
async function api(user, method, route, body) {
	const res = await fetch(API + route, {
		method,
		headers: {
			Authorization: 'Basic ' + Buffer.from(`${user}:${PASSWORDS[user]}`).toString('base64'),
			'OCS-APIRequest': 'true',
			Accept: 'application/json',
			...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
		},
		body: body !== undefined ? JSON.stringify(body) : undefined,
	})
	const text = await res.text()
	if (!res.ok) throw new Error(`${method} ${route} -> ${res.status}: ${text.slice(0, 300)}`)
	return text ? JSON.parse(text) : null
}

/** A course for the safety-staff group with the two tutor questions. Returns its title. */
async function makeCourse(tag) {
	const poolName = `Tutor E2E pool ${tag}`
	const imported = await api('instructor', 'POST', '/pools/import', {
		jsonData: JSON.stringify({ pools: [{ name: poolName, description: 'Tutor E2E', questions: [
			{ text: SINGLE_TEXT, answers: [
				{ text: 'Raise the alarm', is_correct: true },
				{ text: 'Finish your current task', is_correct: false },
				{ text: 'Open all windows', is_correct: false },
				{ text: 'Take the lift', is_correct: false },
			] },
			{ text: OPEN_TEXT, question_type: 'open', answers: [
				{ text: 'The lift can stop between floors or lose power, which traps people; the stairs are the safe route.', is_correct: true },
			] },
		] }] }),
		dry_run: false,
		file_name: 'tutor-e2e.json',
	})
	if (imported.imported_questions !== 2) throw new Error('tutor pool import incomplete: ' + JSON.stringify(imported))
	const title = `Tutor E2E course ${tag}`
	const course = await api('instructor', 'POST', '/courses', { title, description: 'Tutor E2E', ncGroupId: 'safety-staff', profile: 'it' })
	await api('instructor', 'POST', `/courses/${course.id}/pools`, { poolId: imported.pools[0].id, sortOrder: 0 })
	return title
}

/** Learner back to the start: no open tutor session, no AI consent (so reruns see the consent step). */
async function resetLearner(user) {
	const st = await api(user, 'GET', '/tutor/state').catch(() => null)
	if (st?.open_session?.id) await api(user, 'POST', `/tutor/sessions/${st.open_session.id}/end`, {}).catch(() => {})
	await api(user, 'DELETE', '/profile/telos/consent').catch(() => {})
}

async function login(browser, user, viewport) {
	const context = await browser.newContext({ locale: 'en-GB', timezoneId: 'Europe/London', colorScheme: 'light', viewport })
	const page = await context.newPage()
	await page.goto(`${BASE}/index.php/login`)
	await page.fill('#user', user)
	await page.fill('#password', PASSWORDS[user])
	await page.click('button[type=submit]', { timeout: 60000 })
	await page.waitForURL((u) => !u.pathname.includes('/login'), { timeout: 60000 })
	return { context, page }
}

const tutorTab = (page) => page.locator('.main-nav [role=tab]').filter({ hasText: /^\s*Tutor\s*$/ })

/** No horizontal scrolling of the page: nothing sticks out of the window. */
async function expectNoHorizontalOverflow(page) {
	const over = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)
	expect(over, 'page is wider than the window').toBeLessThanOrEqual(1)
}

async function shot(page, name) {
	await page.screenshot({ path: path.join(SHOTS, `${name}.png`), animations: 'disabled', caret: 'hide' })
}

for (const [label, viewport, learner] of [
	['phone 390 px', { width: 390, height: 844 }, 'learner1'],
	['desktop 1280 px', { width: 1280, height: 900 }, 'learner2'],
]) {
	const slug = label.split(' ')[0]

	test.describe(`tutor, AI on, ${label}`, () => {
		test.describe.configure({ mode: 'serial' })
		let courseTitle

		test.beforeAll(async () => {
			await resetLearner(learner)
			courseTitle = await makeCourse(`${slug}-${Date.now()}`)
		})

		test('consent, session, recall -> options -> check -> feedback, self-assessment, summary, profile', async ({ browser }) => {
			const { context, page } = await login(browser, learner, viewport)
			try {
				// The state endpoint of this learner: AI on, consent still missing.
				const before = await page.request.get(`${API}/tutor/state`, { headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' } })
				expect((await before.json()).reason).toBe('consent_required')

				// Tab visible (it also shows while the consent is missing, so the learner can give it).
				await page.goto(APP)
				await expect(tutorTab(page)).toBeVisible()
				await tutorTab(page).click()
				await expect(page.getByRole('heading', { name: 'Tutor', level: 2 })).toBeVisible()
				await expect(page.getByText('The tutor needs your consent to use the AI.')).toBeVisible()

				// Real consent dialog.
				await page.getByRole('button', { name: 'Review the AI consent' }).click()
				const accept = page.getByRole('button', { name: 'Agree and turn on AI' })
				await expect(accept).toBeVisible()
				await accept.click()
				await expect(page.getByRole('region', { name: 'Start a tutor session' })).toBeVisible()
				await expect(page.getByText('AI tutor — answers can be wrong.')).toBeVisible()
				await shot(page, `${slug}-1-start`)

				// Start a session in the course made for this run.
				const select = page.locator('select#tutor-course')
				await expect(select).toBeVisible()
				await select.selectOption({ label: courseTitle })
				await page.getByRole('button', { name: 'Start', exact: true }).click()
				await expect(page.locator('.tutor-card')).toBeVisible()
				await expect(page.getByText(/^Goal: .* card/)).toBeVisible()

				// Walk the cards; whatever order the server picks, each format is checked in full.
				const seen = { recall: false, open: false }
				let previous = null
				for (let i = 0; i < 4; i++) {
					const nothingDue = page.getByText('Nothing is due right now. You can end the session.')
					const question = page.locator('.tutor-card__question')
					await expect(question.or(nothingDue)).toBeVisible()
					if (await nothingDue.isVisible()) break
					// after "Next card" the old card stays on screen until the next one arrives
					if (previous !== null) {
						await expect(question.filter({ hasNotText: previous }).or(nothingDue)).toBeVisible()
						if (await nothingDue.isVisible()) break
					}
					const text = (await question.textContent()) || ''
					previous = text

					if (text.includes('smoke detector')) {
						seen.recall = true
						// recall: the question without options, free answer first
						await expect(page.locator('.tutor-card__option')).toHaveCount(0)
						await expectNoHorizontalOverflow(page)
						await shot(page, `${slug}-2-recall`)
						await page.getByLabel('Answer in your own words').fill('Raise the alarm')
						await page.getByRole('button', { name: 'Submit' }).click()
						// options appear, nothing is graded yet, the check needs a choice and a confidence
						await expect(page.locator('.tutor-card__option')).toHaveCount(4)
						await expect(page.locator('.tutor-card__badge')).toHaveCount(0)
						await expect(page.getByRole('button', { name: 'Check answer' })).toBeDisabled()
						await page.locator('.tutor-card__option', { hasText: 'Raise the alarm' }).click()
						await expect(page.getByRole('button', { name: 'Check answer' })).toBeDisabled()
						await page.getByRole('radio', { name: 'Sure', exact: true }).click()
						await expectNoHorizontalOverflow(page)
						await shot(page, `${slug}-3-options`)
						await page.getByRole('button', { name: 'Check answer' }).click()
						// feedback: verdict, solution unlocked, schedule
						await expect(page.getByText('Correct.', { exact: true })).toBeVisible()
						await expect(page.locator('.tutor-card__option', { hasText: 'Raise the alarm' }).locator('.tutor-card__badge')).toHaveText('Correct answer')
						await expect(page.getByText(/Next review in \d+ days?\./)).toBeVisible()
						await expectNoHorizontalOverflow(page)
						await shot(page, `${slug}-4-feedback`)
					} else if (text.includes('lift must not be used')) {
						seen.open = true
						// open card: answer, then the model answer and the self-assessment
						await page.getByLabel('Your answer').fill('Because the lift can get stuck and trap people.')
						await page.getByRole('button', { name: 'Submit' }).click()
						await expect(page.getByText('Compare your answer with the model answer. How well did you recall it?')).toBeVisible()
						await expect(page.getByText('Model answer:')).toBeVisible()
						await expectNoHorizontalOverflow(page)
						await shot(page, `${slug}-5-self-assess`)
						await page.getByRole('button', { name: 'Partly' }).click()
						await expect(page.getByText(/Next review in \d+ days?\./)).toBeVisible()
					} else {
						throw new Error(`unexpected card: ${text}`)
					}
					await page.getByRole('button', { name: 'Next card' }).click()
				}
				expect(seen, 'both card formats were played').toEqual({ recall: true, open: true })

				// Both cards done: nothing is due, the session ends with a summary.
				await expect(page.getByText('Nothing is due right now. You can end the session.')).toBeVisible()
				await page.getByRole('button', { name: 'End session' }).click()
				const summary = page.getByRole('region', { name: 'Session summary' })
				await expect(summary).toBeVisible()
				await expect(summary.getByText('Cards: 2')).toBeVisible()
				await expect(summary.getByText(/Right on the first try: 1/)).toBeVisible()
				await expect(summary.getByText(/Due tomorrow: \d+/)).toBeVisible()
				await expectNoHorizontalOverflow(page)
				await shot(page, `${slug}-6-summary`)

				// "What the tutor knows about me" opens the profile section of the settings.
				await page.getByRole('button', { name: 'Start a new session' }).click()
				await page.getByRole('button', { name: 'What the tutor knows about me' }).click()
				await expect(page).toHaveURL(/section=tutor-profile/)
				await expect(page.getByText('These are the teaching preferences and misunderstandings the AI tutor has stored about you.')).toBeVisible()
				await expect(page.getByText('Course leads never see this.')).toBeVisible()
				await shot(page, `${slug}-7-profile`)
			} finally {
				await context.close()
			}
		})
	})
}

test.describe('tutor, AI off', () => {
	test.describe.configure({ mode: 'serial' })
	let adminForm

	test.afterAll(async () => {
		// Whatever happened: AI back on, as the seed had it.
		if (adminForm) await api('admin', 'PUT', '/settings/admin', { ...adminForm, ai_enabled: 'yes' })
	})

	test('AI switched off: no Tutor tab and the state says why', async ({ browser }) => {
		const current = await api('admin', 'GET', '/settings/admin')
		expect(current.ai_enabled, 'seed has AI on (GAMIFICATION=on)').toBe('yes')
		adminForm = {
			daily_challenge_enabled: current.daily_challenge_enabled ?? 'no',
			default_language: current.default_language ?? 'en',
			max_import_size_mb: Number(current.max_import_size_mb ?? 5),
			gamification_enabled: current.gamification_enabled ?? 'yes',
			allow_course_instructor_fallback: current.allow_course_instructor_fallback ?? 'no',
			exam_attempt_limit_per_day: Number(current.exam_attempt_limit_per_day ?? 5),
			exam_attempt_cooldown_minutes: Number(current.exam_attempt_cooldown_minutes ?? 10),
			ai_provider: current.ai_provider,
			ai_ollama_url: current.ai_ollama_url,
			ai_ollama_model: current.ai_ollama_model,
		}
		await api('admin', 'PUT', '/settings/admin', { ...adminForm, ai_enabled: 'no' })

		const { context, page } = await login(browser, 'learner3', { width: 1280, height: 900 })
		try {
			const res = await page.request.get(`${API}/tutor/state`, { headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' } })
			const body = await res.json()
			expect(body.available).toBe(false)
			expect(body.reason).toBe('ai_unavailable')
			await page.goto(APP)
			// Wait for the app to be up (another tab of the same bar is there), then: no Tutor tab.
			await expect(page.locator('.main-nav [role=tab]').first()).toBeVisible()
			await page.waitForLoadState('networkidle')
			await expect(tutorTab(page)).toHaveCount(0)
			// Deep link: the route does not conjure the tab either.
			await page.goto(`${APP}/tutor`)
			await expect(page.locator('.main-nav [role=tab]').first()).toBeVisible()
			await expect(tutorTab(page)).toHaveCount(0)
			await shot(page, 'off-no-tab')
		} finally {
			await context.close()
		}
	})
})
