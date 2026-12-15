import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

/**
 * API client for course certification config + pass status (Phase 154).
 *
 * Consumed by CourseTabVerwaltung.vue (instructor cert config) and
 * CourseSummary.vue (student pass status) in 154-05.
 */

/**
 * Update cert configuration for a course (instructor only).
 * @param {number} courseId — the course to configure
 * @param {object} config — any subset of: certEnabled, certPassPercent, certRequiredPoolIds, certValidityDays,
 *   examQuestions, examMinutes (GitHub #47: course default of the exam scope, 0 = none),
 *   examAttemptLimit (GitHub #87: counting attempts per pool and cycle, 0 = unlimited),
 *   examReview (review after a graded exam: 'full' | 'wrong' | 'score')
 * @return {Promise<object>} updated cert config fields
 */
export async function updateCertConfig(courseId, config) {
	const response = await axios.patch(
		generateUrl(`/apps/learning/api/courses/${courseId}/cert-config`),
		config,
	)
	return response.data
}

/**
 * Update a course's practice exam (Codeberg #9). Instructor-only; any subset of
 * { practiceEnabled, practiceQuestions, practiceMinutes, practicePassPercent, practiceRequiredOnly }.
 * practiceMinutes 0 = no time limit. Response keys are snake_case.
 * @param {number} courseId — the course to configure
 * @param {object} config — fields to change
 * @return {Promise<{practice_enabled: boolean, practice_questions: number, practice_minutes: number, practice_pass_percent: number, practice_required_only: boolean}>}
 */
export async function updatePracticeConfig(courseId, config) {
	const response = await axios.patch(
		generateUrl(`/apps/learning/api/courses/${courseId}/practice-exam-config`),
		config,
	)
	return response.data
}

/**
 * Get the pass status for the current user in a course.
 * Returns 403 if the user is not enrolled (IDOR guard enforced server-side).
 * @param {number} courseId — the course to evaluate
 * @return {Promise<{applicable: boolean, passed: boolean, score: number|null, threshold: number, poolsMastered: boolean, passedAt: number|null}>}
 */
export async function getPassStatus(courseId) {
	const response = await axios.get(
		generateUrl(`/apps/learning/api/courses/${courseId}/pass-status`),
	)
	return response.data
}
