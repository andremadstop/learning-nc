/**
 * Course type "notice" (WP3) end to end, in a real browser: the path the first users take.
 *
 * Run with tests/e2e/notice.config.cjs against a throwaway instance (header of that file). The
 * spec brings its own notice: through the API the instructor creates it, uploads one Markdown
 * document and publishes it. Then, in the browser:
 *   1. the instructor assigns a learner on the Participants tab; the report lists them as open;
 *   2. the learner sees the chip on the course card, the text and the due date, cannot confirm
 *      before opening the document, opens it, confirms, and sees "Confirmed on time";
 *   3. the instructor's report counts the confirmation as on time.
 * Each run uses a new notice, so reruns do not meet an earlier confirmation.
 */
const { test, expect } = require('@playwright/test')
const fs = require('fs')
const path = require('path')

const STATE_FILE = process.env.PERSONA_STATE
if (!STATE_FILE) throw new Error('notice.spec.js needs PERSONA_STATE (path of the instance.env of scripts/screenshots/run.sh up)')
const state = {}
for (const line of fs.readFileSync(STATE_FILE, 'utf8').split('\n')) {
	const m = line.match(/^([A-Z_]+)='(.*)'$/)
	if (m) state[m[1]] = m[2]
}
const SHOTS = path.join(path.dirname(STATE_FILE), 'notice-shots')
fs.mkdirSync(SHOTS, { recursive: true })

const BASE = state.URL
const APP = `${BASE}/index.php/apps/learning`
const API = `${APP}/api`
const PASSWORDS = { instructor: state.INSTRUCTOR_PASS, learner1: state.LEARNER_PASS }
const LEARNER = 'learner1'

function authHeaders(user) {
	return {
		Authorization: 'Basic ' + Buffer.from(`${user}:${PASSWORDS[user]}`).toString('base64'),
		'OCS-APIRequest': 'true',
		Accept: 'application/json',
	}
}

/** A call to the app's API as `user` (basic auth, like persona-sweep/seed.mjs). */
async function api(user, method, route, body) {
	const isForm = body instanceof FormData
	const res = await fetch(API + route, {
		method,
		headers: { ...authHeaders(user), ...(body !== undefined && !isForm ? { 'Content-Type': 'application/json' } : {}) },
		body: body === undefined ? undefined : (isForm ? body : JSON.stringify(body)),
	})
	const text = await res.text()
	if (!res.ok) throw new Error(`${method} ${route} -> ${res.status}: ${text.slice(0, 300)}`)
	return text ? JSON.parse(text) : null
}

async function login(browser, user) {
	const context = await browser.newContext({ locale: 'en-GB', timezoneId: 'Europe/Berlin', colorScheme: 'light', viewport: { width: 1280, height: 900 } })
	const page = await context.newPage()
	await page.goto(`${BASE}/index.php/login`)
	await page.fill('#user', user)
	await page.fill('#password', PASSWORDS[user])
	await page.click('button[type=submit]', { timeout: 60000 })
	await page.waitForURL((u) => !u.pathname.includes('/login'), { timeout: 60000 })
	return { context, page }
}

async function openCourse(page, title) {
	await page.goto(APP)
	await page.locator('.main-nav [role=tab]').filter({ hasText: 'Courses' }).first().click()
	await page.locator('.course-card .course-card-open', { hasText: title }).first().click()
	await page.locator('.mega-tab-selector [role=tab]').first().waitFor({ timeout: 15000 })
}

async function openArea(page, label) {
	await page.locator('.mega-tab-selector [role=tab]').filter({ hasText: label }).first().click()
}

async function shot(page, name) {
	await page.screenshot({ path: path.join(SHOTS, `${name}.png`), animations: 'disabled', caret: 'hide', fullPage: true })
}

test.describe('notice: assign, open, confirm, report', () => {
	test.describe.configure({ mode: 'serial' })
	const title = `House rules ${Date.now()}`
	let courseId

	test.beforeAll(async () => {
		const course = await api('instructor', 'POST', '/courses', { title, profile: 'notice', deadlineDays: 10 })
		courseId = course.id ?? course.course?.id
		expect(courseId).toBeTruthy()
		await api('instructor', 'PUT', `/notices/${courseId}`, { body_md: 'Please read the house rules and confirm.' })
		const form = new FormData()
		form.append('file', new Blob(['# House rules\n\nQuiet hours start at 10 pm.\n'], { type: 'text/markdown' }), 'house-rules.md')
		form.append('title', 'House rules')
		await api('instructor', 'POST', `/notices/${courseId}/documents`, form)
		await api('instructor', 'POST', `/notices/${courseId}/publish`, {})
	})

	test('the instructor assigns a learner, who shows as open', async ({ browser }) => {
		const { context, page } = await login(browser, 'instructor')
		try {
			await openCourse(page, title)
			await openArea(page, 'Assignment & report')
			const assignment = page.locator('[data-test="notice-assignment"]')
			await expect(assignment).toBeVisible()
			await expect(page.locator('[data-test="notice-assignees-empty"]')).toBeVisible()

			await assignment.locator('input').first().fill(LEARNER)
			const option = page.locator('.vs__dropdown-option').first()
			await expect(option).toBeVisible({ timeout: 15000 })
			await option.click()
			await page.locator('[data-test="notice-assign-add"]').click()
			await expect(page.locator('[data-test="notice-assign-result"]')).toContainText('Assigned: 1')
			await expect(page.locator('[data-test="notice-assignees"] li')).toHaveCount(1)

			const report = page.locator('[data-test="notice-report"]')
			await expect(report.locator('[data-test="notice-report-table"]')).toBeVisible()
			await expect(report.locator('.notice-report__chip').first()).toHaveText('Open')
			await shot(page, '1-instructor-assigned')
		} finally {
			await context.close()
		}
		const assignees = await api('instructor', 'GET', `/notices/${courseId}/assignees`)
		expect(assignees.assignees.filter((a) => !a.left_at)).toHaveLength(1)
	})

	test('the learner opens the document, confirms, and sees "on time"', async ({ browser }) => {
		const { context, page } = await login(browser, LEARNER)
		try {
			await page.goto(APP)
			await page.locator('.main-nav [role=tab]').filter({ hasText: 'Courses' }).first().click()
			const card = page.locator('.course-card', { hasText: title }).first()
			await expect(card.locator('[data-test="notice-state"]')).toHaveText('Open')
			await expect(card.locator('[data-test="notice-next-due"]')).toContainText('Due on')
			await shot(page, '2-learner-card')

			await card.locator('.course-card-open').click()
			await page.locator('.mega-tab-selector [role=tab]').first().waitFor({ timeout: 15000 })
			await openArea(page, 'Notice')
			await expect(page.getByText('Please read the house rules and confirm.').filter({ visible: true })).toBeVisible()
			const status = page.locator('[data-test^="notice-document-status-"]').first()
			await expect(status).toHaveText('Open')
			await expect(page.locator('[data-test^="notice-document-due-"]').first()).toContainText('Due on')

			const confirm = page.locator('[data-test^="document-confirm-"]').first()
			await expect(confirm).toBeDisabled()
			await expect(page.locator('[data-test^="document-open-first-"]').first()).toBeVisible()
			await shot(page, '3-learner-before-open')

			// Markdown opens in the in-app reader; its load records the open
			await page.locator('[data-test^="document-open-"]').first().click()
			await expect(page.getByText('Quiet hours start at 10 pm.')).toBeVisible({ timeout: 15000 })
			await page.keyboard.press('Escape')
			await expect(confirm).toBeEnabled({ timeout: 15000 })
			await confirm.click()
			await expect(status).toHaveText('Confirmed on time', { timeout: 15000 })
			await expect(page.locator('[data-test^="notice-document-due-"]')).toHaveCount(0)
			await shot(page, '4-learner-confirmed')
		} finally {
			await context.close()
		}
		const me = await api(LEARNER, 'GET', `/notices/${courseId}/me`)
		expect(me.documents[0].status).toBe('on_time')
	})

	test('the instructor\'s report counts it as on time', async ({ browser }) => {
		const { context, page } = await login(browser, 'instructor')
		try {
			await openCourse(page, title)
			await openArea(page, 'Assignment & report')
			const report = page.locator('[data-test="notice-report"]')
			await expect(report.locator('.notice-report__chip').first()).toHaveText('Confirmed on time')
			await expect(report.locator('[data-test^="notice-report-counts-"]').first()).toContainText('1 assigned: 1 on time')
			await report.locator('[data-test="notice-report-status"] button').first().click()
			await page.locator('[data-test="notice-report-status-option-on_time"]').click()
			await expect(report.locator('[data-test="notice-report-empty"]')).toBeVisible()
			await shot(page, '5-instructor-report')
		} finally {
			await context.close()
		}
	})
})
