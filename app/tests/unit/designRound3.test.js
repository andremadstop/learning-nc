/**
 * Findings of the design review: what the course asks for comes before the extras, and the way from
 * one passed exam to the next one starts a fresh exam.
 */
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it, vi } from 'vitest'

vi.hoisted(() => {
	globalThis.t = (_app, text) => text
	globalThis.n = (_app, s, p, c) => (c === 1 ? s : p)
})
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))

import CourseTabLernraum from '../../src/components/CourseTabLernraum.vue'

const read = (path) => readFileSync(resolve(__dirname, '../..', path), 'utf8')

describe('from an exam result to the next exam', () => {
	const context = () => {
		const calls = []
		return {
			calls,
			coursePools: [{ pool_id: 3 }, { pool_id: 4 }],
			onExamBack: () => calls.push('closed'),
			$el: { querySelector: () => ({ focus: () => calls.push('focused') }) },
			$nextTick: async () => { calls.push('rendered') },
			selectLearningPool: async (pool) => { calls.push(pool.pool_id) },
		}
	}

	it('closes the finished exam before the next pool opens', async () => {
		const ctx = context()
		await CourseTabLernraum.methods.openNextExam.call(ctx, 4)
		expect(ctx.calls).toEqual(['closed', 'rendered', 4, 'rendered', 'focused'])
	})

	it('stays on the list for a pool the course no longer has', async () => {
		const ctx = context()
		await CourseTabLernraum.methods.openNextExam.call(ctx, 99)
		expect(ctx.calls).toEqual(['closed', 'rendered'])
	})
})

describe('exams that cannot be started now', () => {
	it('names the locked and the waiting pools to the exam result', () => {
		const guide = CourseTabLernraum.computed.examGuide.call({
			isInstructor: false,
			course: {},
			guideAbschlussTabs: [],
			isVisibleSubTab: () => false,
			coursePools: [{ pool_id: 3 }, { pool_id: 4, locked_for_student: true }, { pool_id: 5 }],
			examPoolWaitSeconds: (pool) => (pool.pool_id === 5 ? 60 : 0),
		})
		expect(guide.blockedPools).toEqual([4, 5])
	})

	it('leaving an exam reads the course again, because it may have unlocked a pool', () => {
		const $emit = vi.fn()
		CourseTabLernraum.methods.onExamBack.call({ $emit, resetLearningPoolSelection: vi.fn(), showExamCertStatus: false })
		expect($emit).toHaveBeenCalledWith('exam-closed')
		expect(read('src/components/CourseDetail.vue')).toContain('@exam-closed="refreshCourseDetail"')
	})
})

describe('order on the page', () => {
	it('the simulators come after the pools, for learners and instructors', () => {
		const source = read('src/components/CourseTabLernraum.vue')
		const lists = [...source.matchAll(/class="pool-list"/g)].map((m) => m.index)
		const tools = [...source.matchAll(/class="course-tools-callout"/g)].map((m) => m.index)
		expect(tools).toHaveLength(2)
		expect(lists[0]).toBeLessThan(tools[0])
		expect(tools[0]).toBeLessThan(lists[1])
		expect(lists[1]).toBeLessThan(tools[1])
	})

	it('the league names the action right after the player, in the head and in the rows', () => {
		const source = read('src/components/LeagueTab.vue')
		const order = (...parts) => parts.map((part) => source.indexOf(part))
		const head = order("'Player')", "'Action')", "'Played')")
		const row = order('<td>{{ row.display_name }}', 'row.can_challenge', '<td>{{ row.played }}')
		for (const positions of [head, row]) {
			expect(Math.min(...positions)).toBeGreaterThan(0)
			expect(positions).toEqual([...positions].sort((a, b) => a - b))
		}
	})
})
