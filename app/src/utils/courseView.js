/**
 * Pure helpers for how a course is shown to the current viewer (GitHub #35).
 *
 * The student view is a UI preview only. The server still enforces every permission from the
 * real course membership; nothing here grants or removes a right. It only decides which tabs
 * the browser renders. What the instructor does in the preview is real (an exam attempt is
 * stored like any other), but the server never certifies an instructor of the course
 * (PassCriteriaService), so the preview leaves no certificate or compliance record behind.
 */

import { shouldShowCompletionTab } from './cert-report.js'

/**
 * Whether the viewer gets the instructor tabs of a course.
 *
 * Only the course membership counts (course.is_instructor, computed by the server). The global
 * role does not: an instructor enrolled as a student in a colleague's course is a student there,
 * and a global student enrolled as a co-instructor is an instructor there. The student view
 * turns the instructor tabs off without touching the membership.
 *
 * @param {object|null|undefined} course - the course detail (snake_case fields)
 * @param {boolean} studentViewActive - the instructor switched on the student view
 * @return {boolean}
 */
export function actsAsCourseInstructor(course, studentViewActive) {
	return course?.is_instructor === true && studentViewActive !== true
}

/**
 * GitHub #63: an instructor of the course who previews it in the student view. He is no learner
 * of it (the server answers his own learner record with 404, CourseService::getStudentDetail), so
 * the learner's own progress views show a note instead of asking for a record that cannot exist.
 *
 * @param {object|null|undefined} course - the course detail (snake_case fields)
 * @param {boolean} actsAsInstructor - see actsAsCourseInstructor()
 * @return {boolean}
 */
export function previewsCourseAsStudent(course, actsAsInstructor) {
	return course?.is_instructor === true && actsAsInstructor !== true
}

/**
 * Whether the course is a notice ("Aushang"): documents to read and confirm by a deadline,
 * without lessons, exams or games. The server sets course_type once on create; a course from
 * before the type existed has none and is a normal course.
 *
 * @param {object|null|undefined} course - the course detail or list entry (snake_case fields)
 * @return {boolean}
 */
export function isNoticeCourse(course) {
	return course?.course_type === 'notice'
}

/** Notices: the deadline a new notice starts with, and the quick choices next to the free field. */
export const NOTICE_DEFAULT_DEADLINE_DAYS = 10
export const NOTICE_DEADLINE_CHOICES = Object.freeze([7, 10, 14, 30])

/**
 * The due date of someone assigned to a new notice right now: the end (23:59:59) of the day
 * `days` calendar days ahead, in the browser's timezone, as the server counts it in the notice's
 * zone. Calendar days, not days × 24 h, so a daylight saving change does not move the day.
 *
 * @param {number|string|null|undefined} days - the deadline in days; only whole numbers 1..365 count
 * @param {Date} [now] - the assignment time
 * @return {Date|null} null for anything outside 1..365
 */
export function noticeDuePreview(days, now = new Date()) {
	const n = typeof days === 'string' && days.trim() !== '' ? Number(days) : days
	if (!Number.isInteger(n) || n < 1 || n > 365) {
		return null
	}
	const due = new Date(now.getFullYear(), now.getMonth(), now.getDate() + n, 23, 59, 59)
	return due
}

/**
 * The mega-tab ids of a notice course, in display order. Instructors get the notice itself (its
 * documents, in the Lernraum's materials leaf: "Aushang"), the assignment and report area
 * (Teilnehmer: "Zuweisung & Bericht") and the administration; learners get the notice only.
 * CourseDetail gives them their labels.
 *
 * @param {boolean} actsAsInstructor - see actsAsCourseInstructor()
 * @return {string[]}
 */
export function noticeMegaTabs(actsAsInstructor) {
	return actsAsInstructor === true ? ['lernraum', 'teilnehmer', 'verwaltung'] : ['lernraum']
}

/**
 * GitHub #75: leaves that moved. A bookmark on the old required-content tab of learners
 * ('videos') or of the course administration ('required-content') opens the learning materials.
 */
export const LEGACY_TAB_ALIASES = Object.freeze({
	videos: 'materials',
	'required-content': 'materials',
})

/**
 * The leaf tabs of the Lernraum, in display order. CourseDetail (routing, default tab) and
 * CourseTabLernraum (the sub-navigation) both read this list, so they cannot drift apart:
 * CourseDetail used to always list Training and never the required content.
 *
 * @param {object|null|undefined} course - the course detail (snake_case fields)
 * @param {object} options
 * @param {boolean} options.actsAsInstructor - see actsAsCourseInstructor()
 * @param {boolean} options.hasCourseTools - at least one simulator is enabled for the course
 * @param {boolean} options.hasVideos - the course has required content (videos or documents)
 * @param {boolean} options.aiEnabled - the admin switched the AI assistant on (GET /api/settings/tools);
 *   the knowledge import only feeds the assistant, so without it the tab is left out
 * @return {string[]}
 */
export function lernraumTabIds(course, { actsAsInstructor = false, hasCourseTools = false, hasVideos = false, aiEnabled = false } = {}) {
	// A notice has its documents and nothing else, for both roles.
	if (isNoticeCourse(course)) {
		return ['materials']
	}
	if (actsAsInstructor) {
		const tabs = ['pools']
		if (hasCourseTools) tabs.push('tools')
		tabs.push('curriculum', 'materials')
		if (aiEnabled) tabs.push('knowledge')
		return tabs
	}
	const modeConfig = course?.mode_config || {}
	const enabled = (key) => modeConfig[key] !== false
	const tabs = []
	// GitHub #35: learners read the material before they practise and take the exam, so the
	// material comes before the learning modes. GitHub #75: one "Learning materials" tab holds
	// the required content (to confirm or watch) and the optional files; the separate required
	// content tab is gone.
	// GitHub #90 (U2): learners get has_material_folder instead of the folder path
	if (course?.material_folder || course?.has_material_folder || hasVideos) tabs.push('materials')
	if (enabled('training')) tabs.push('training')
	if (enabled('leitner')) tabs.push('leitner')
	if (enabled('exam')) tabs.push('exam')
	// Codeberg #9: independent of mode_config.exam, which governs the pool exam tab —
	// a course can offer its own practice exam with the preset exam switched off.
	if (course?.practice_enabled) tabs.push('practice')
	if (hasCourseTools) tabs.push('tools')
	return tabs
}

/**
 * The leaf tabs of the Wettbewerb (competition) area, in display order. CourseDetail (routing,
 * whether the mega-tab shows at all) and CourseTabWettbewerb (the sub-navigation) both read
 * this list (GitHub #36).
 *
 * League, Arena (Duel and Gameshow) and Adventure are game modes: each needs its course switch on
 * and the admin's gamification on, for instructors too (GitHub #51/#53: an instructor saw Arena as
 * an empty page and League and Adventure despite their switches being off). Arena has no switch of
 * its own, it is the home of Duel and Gameshow. The leaderboard ranks learners by XP; with
 * gamification off it is gone for everyone, instructors included (GitHub #70, overrides the #36
 * rule that kept it for instructors): ranking colleagues is the competition the switch removes.
 *
 * @param {object|null|undefined} course - the course detail (snake_case fields)
 * @param {object} options
 * @param {boolean} options.gamificationEnabled - the admin's global switch; anything but false counts as on
 * @return {string[]} the same list for every role; callers may still pass actsAsInstructor, it no
 *   longer changes anything (GitHub #70)
 */
export function wettbewerbTabIds(course, { gamificationEnabled = true } = {}) {
	// A notice has no competition, whatever the admin switch says (and a deep link finds no leaf).
	if (isNoticeCourse(course)) {
		return []
	}
	const modeConfig = course?.mode_config || {}
	const gameOn = gamificationEnabled !== false
	const enabled = (key) => gameOn && modeConfig[key] !== false
	const tabs = []
	if (gameOn) tabs.push('leaderboard')
	if (enabled('league')) tabs.push('league')
	if (enabled('duel') || enabled('gameshow')) tabs.push('arena')
	if (enabled('abenteuer')) tabs.push('abenteuer')
	return tabs
}

/**
 * Whether the learner's own course progress ("Mein Fortschritt") still has something to show.
 * With gamification and Leitner both off, XP, level, badges and the boxes are gone; what is left
 * is the list of recent sessions and the accuracy per pool, and a course with a completion tab
 * shows both there (GitHub #36; CourseRecentSessions with showPoolAccuracy). Without a completion
 * tab the progress tab stays, it is their only home.
 *
 * @param {object|null|undefined} course - the course detail (snake_case fields)
 * @param {boolean} gamificationEnabled - the admin's global switch; anything but false counts as on
 * @return {boolean}
 */
export function learnerHasProgressTab(course, gamificationEnabled = true) {
	const leitnerEnabled = course?.mode_config?.leitner !== false
	return gamificationEnabled !== false || leitnerEnabled || !shouldShowCompletionTab(course)
}

/**
 * The leaf tabs of the Teilnehmer (participants) area, in display order. CourseDetail (routing,
 * whether the mega-tab shows at all) and CourseTabTeilnehmer (the sub-navigation) both read this
 * list (GitHub #36).
 *
 * Learners land on their own progress first. The class register has its own course switch
 * (mode_config.classbook, a missing key counts as on); without visible profiles it showed an
 * empty page as the first thing a learner saw. The completion tab is no leaf here for learners,
 * it is an area of its own (abschlussTabIds). An empty list hides the area. Instructors keep
 * every leaf.
 *
 * @param {object|null|undefined} course - the course detail (snake_case fields)
 * @param {object} options
 * @param {boolean} options.actsAsInstructor - see actsAsCourseInstructor()
 * @param {boolean} options.gamificationEnabled - the admin's global switch; anything but false counts as on
 * @return {string[]}
 */
export function teilnehmerTabIds(course, { actsAsInstructor = false, gamificationEnabled = true } = {}) {
	// A notice: its instructors manage the people (co-instructors for now), learners have no area.
	if (isNoticeCourse(course)) {
		return actsAsInstructor ? ['members'] : []
	}
	if (actsAsInstructor) {
		return ['members', 'classbook', 'progress', 'heatmap', 'weak-questions', 'class-profile', 'summary']
	}
	const modeConfig = course?.mode_config || {}
	const tabs = []
	if (learnerHasProgressTab(course, gamificationEnabled)) tabs.push('my-progress')
	if (modeConfig.classbook !== false) tabs.push('classbook')
	return tabs
}

/**
 * The leaf tabs of the learners' Abschluss (completion) area: the course summary with the
 * certificate and the recent sessions (GitHub #36). A certifying course always has it (the
 * certificate lives there, GitHub #35); course_summary only releases the summary statistics
 * inside it. Instructors reach the summary and the compliance report under Teilnehmer, as before.
 *
 * @param {object|null|undefined} course - the course detail (snake_case fields)
 * @param {object} options
 * @param {boolean} options.actsAsInstructor - see actsAsCourseInstructor()
 * @return {string[]}
 */
export function abschlussTabIds(course, { actsAsInstructor = false } = {}) {
	// A notice has no completion area: no certificate, no summary.
	if (isNoticeCourse(course)) return []
	if (actsAsInstructor) return []
	return shouldShowCompletionTab(course) ? ['summary'] : []
}

/**
 * The leaf tabs of the Kommunikation area, in display order. CourseDetail (routing, deep links)
 * and CourseTabKommunikation (the sub-navigation) both read this list (GitHub #40).
 *
 * Learning partners have their own course switch (mode_config.buddies, a missing key counts as
 * on), so a mandatory training can leave them out; a deep link to the hidden leaf then falls back
 * to the feed. The swarm feeds the AI assistant's course knowledge and exists only while the
 * admin has AI on (GitHub #35). Instructors keep their three leaves. Learners always get
 * "my-questions", where they ask the instructors and read the answers without VirtuProf (#59).
 *
 * @param {object|null|undefined} course - the course detail (snake_case fields)
 * @param {object} options
 * @param {boolean} options.actsAsInstructor - see actsAsCourseInstructor()
 * @param {boolean} options.aiEnabled - the admin switched the AI assistant on
 * @return {string[]}
 */
export function kommunikationTabIds(course, { actsAsInstructor = false, aiEnabled = false } = {}) {
	// A notice has no communication area for either role.
	if (isNoticeCourse(course)) {
		return []
	}
	if (actsAsInstructor) {
		return ['announcements', 'feed', 'requests']
	}
	const tabs = ['feed', 'my-questions']
	if (buddiesEnabled(course)) tabs.push('buddies')
	if (aiEnabled) tabs.push('schwarm')
	return tabs
}

/**
 * Whether the course shows learning partners (mode_config.buddies, GitHub #40). A course saved
 * before the switch existed keeps them.
 *
 * @param {object|null|undefined} course - the course detail (snake_case fields)
 * @return {boolean}
 */
export function buddiesEnabled(course) {
	return course?.mode_config?.buddies !== false
}

/**
 * GitHub #92: where the primary button under the learning materials leads once all required
 * content is completed. The exam, when it is the next step: the course certifies or locks the
 * exam until the required content is done. Otherwise the next tab of the Lernraum after the
 * materials (Training, Leitner, … as the course offers them), else the completion area.
 *
 * @param {object|null|undefined} course - the course detail (snake_case fields)
 * @param {object} options
 * @param {string[]} options.lernraumTabs - lernraumTabIds() for this viewer
 * @param {string[]} [options.abschlussTabs] - abschlussTabIds() for this viewer
 * @return {string|null} a leaf tab id, or null when nothing follows
 */
export function materialsNextStep(course, { lernraumTabs = [], abschlussTabs = [] } = {}) {
	const examIsNext = course?.cert_enabled === true || course?.video_gate_enabled === true
	if (examIsNext && lernraumTabs.includes('exam')) {
		return 'exam'
	}
	const index = lernraumTabs.indexOf('materials')
	const after = index >= 0 ? lernraumTabs.slice(index + 1) : []
	if (after.length > 0) {
		return after[0]
	}
	return abschlussTabs.includes('summary') ? 'summary' : null
}
