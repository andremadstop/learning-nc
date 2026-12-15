import { describe, expect, it } from 'vitest'
import {
	abschlussTabIds,
	isNoticeCourse,
	kommunikationTabIds,
	lernraumTabIds,
	NOTICE_DEADLINE_CHOICES,
	NOTICE_DEFAULT_DEADLINE_DAYS,
	noticeDuePreview,
	noticeMegaTabs,
	teilnehmerTabIds,
	wettbewerbTabIds,
} from '../../src/utils/courseView.js'

// Course type "notice" (Aushang): documents to read and confirm, without lessons or exams. The
// server sets course_type once; these helpers decide which areas the course shows.

const notice = { id: 5, course_type: 'notice', mode_config: { training: false, exam: false }, has_material_folder: true }
const course = { id: 6, course_type: 'course', mode_config: {}, has_material_folder: true }

describe('isNoticeCourse', () => {
	it('is true only for course_type notice', () => {
		expect(isNoticeCourse(notice)).toBe(true)
		expect(isNoticeCourse(course)).toBe(false)
		// a course listed before the column existed has no type: a normal course
		expect(isNoticeCourse({ id: 1 })).toBe(false)
		expect(isNoticeCourse(null)).toBe(false)
		expect(isNoticeCourse(undefined)).toBe(false)
	})
})

describe('noticeMegaTabs', () => {
	it('gives instructors the notice, assignment and report, and the administration', () => {
		expect(noticeMegaTabs(true)).toEqual(['lernraum', 'teilnehmer', 'verwaltung'])
	})

	it('gives learners the notice only (also an instructor in the student view)', () => {
		expect(noticeMegaTabs(false)).toEqual(['lernraum'])
		expect(noticeMegaTabs(undefined)).toEqual(['lernraum'])
	})
})

describe('lernraumTabIds for a notice', () => {
	it('is the materials leaf for both roles, whatever the course switches say', () => {
		expect(lernraumTabIds(notice, { actsAsInstructor: true, hasCourseTools: true, aiEnabled: true })).toEqual(['materials'])
		expect(lernraumTabIds(notice, { actsAsInstructor: false })).toEqual(['materials'])
		// even before the folder exists or a document is required
		expect(lernraumTabIds({ course_type: 'notice' }, {})).toEqual(['materials'])
	})

	it('leaves a normal course as before', () => {
		expect(lernraumTabIds(course, { actsAsInstructor: true })).toEqual(['pools', 'curriculum', 'materials'])
		expect(lernraumTabIds(course, { actsAsInstructor: false })).toEqual(['materials', 'training', 'leitner', 'exam'])
	})
})

describe('teilnehmerTabIds for a notice', () => {
	it('shows instructors the members, learners nothing', () => {
		expect(teilnehmerTabIds(notice, { actsAsInstructor: true })).toEqual(['members'])
		expect(teilnehmerTabIds(notice, { actsAsInstructor: false })).toEqual([])
	})

	it('leaves a normal course as before', () => {
		expect(teilnehmerTabIds(course, { actsAsInstructor: false })).toEqual(['my-progress', 'classbook'])
	})
})

describe('Wettbewerb, Kommunikation and Abschluss of a notice', () => {
	it('have no leaves for either role, whatever the switches say', () => {
		const certifying = { ...notice, cert_enabled: true, mode_config: { course_summary: true } }
		expect(wettbewerbTabIds(notice, { gamificationEnabled: true })).toEqual([])
		expect(wettbewerbTabIds({ course_type: 'notice' }, {})).toEqual([])
		expect(kommunikationTabIds(notice, { actsAsInstructor: true, aiEnabled: true })).toEqual([])
		expect(kommunikationTabIds(notice, { actsAsInstructor: false, aiEnabled: true })).toEqual([])
		expect(abschlussTabIds(certifying, { actsAsInstructor: false })).toEqual([])
	})

	it('leave a normal course as before', () => {
		expect(wettbewerbTabIds(course, { gamificationEnabled: true })).toEqual(['leaderboard', 'league', 'arena', 'abenteuer'])
		expect(kommunikationTabIds(course, { actsAsInstructor: true })).toEqual(['announcements', 'feed', 'requests'])
		expect(kommunikationTabIds(course, { actsAsInstructor: false })).toEqual(['feed', 'my-questions', 'buddies'])
		expect(abschlussTabIds({ ...course, cert_enabled: true }, { actsAsInstructor: false })).toEqual(['summary'])
	})
})

describe('noticeDuePreview', () => {
	it('is the end of the day N calendar days ahead', () => {
		const now = new Date(2026, 11, 14, 15, 30, 0)
		const due = noticeDuePreview(10, now)
		expect([due.getFullYear(), due.getMonth(), due.getDate(), due.getHours(), due.getMinutes(), due.getSeconds()])
			.toEqual([2026, 11, 24, 23, 59, 59])
	})

	it('counts calendar days across a month and year end', () => {
		const due = noticeDuePreview(30, new Date(2026, 11, 14, 8, 0, 0))
		expect([due.getFullYear(), due.getMonth(), due.getDate()]).toEqual([2027, 0, 13])
	})

	it('accepts the bounds and refuses anything else', () => {
		const now = new Date(2026, 0, 1, 12, 0, 0)
		expect(noticeDuePreview(1, now)).not.toBeNull()
		expect(noticeDuePreview(365, now)).not.toBeNull()
		expect(noticeDuePreview('14', now)).not.toBeNull()
		for (const bad of [0, 366, -3, 2.5, '', ' ', 'x', null, undefined, NaN]) {
			expect(noticeDuePreview(bad, now)).toBeNull()
		}
	})

	it('preselects 10 days and offers the quick choices', () => {
		expect(NOTICE_DEFAULT_DEADLINE_DAYS).toBe(10)
		expect([...NOTICE_DEADLINE_CHOICES]).toEqual([7, 10, 14, 30])
		expect(NOTICE_DEADLINE_CHOICES).toContain(NOTICE_DEFAULT_DEADLINE_DAYS)
	})
})
