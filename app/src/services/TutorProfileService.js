import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

/**
 * API client of the learner profile of the AI tutor (TutorProfileController, S20) and of the
 * course lead's question review hints (QuestionHintController). The profile endpoints work with
 * the AI off and without consent: viewing and deleting must always be possible.
 */

/** @return {Promise<{preferences: object[], misconceptions: object[], values: object}>} */
export async function getProfile() {
	const response = await axios.get(generateUrl('/apps/learning/api/tutor/profile'))
	return response.data
}

/**
 * @param {{key: string, value: string, courseId?: number}} preference courseId 0 = all courses
 * @return {Promise<{preference: object}>}
 */
export async function setPreference({ key, value, courseId = 0 }) {
	const response = await axios.put(
		generateUrl('/apps/learning/api/tutor/profile/preferences'),
		{ key, value, courseId },
	)
	return response.data
}

/** @return {Promise<{preference: object}>} */
export async function confirmPreference(id) {
	const response = await axios.post(
		generateUrl('/apps/learning/api/tutor/profile/preferences/{id}/confirm', { id }),
	)
	return response.data
}

/** @return {Promise<{preference: object}>} */
export async function rejectPreference(id) {
	const response = await axios.post(
		generateUrl('/apps/learning/api/tutor/profile/preferences/{id}/reject', { id }),
	)
	return response.data
}

/** Removes the row completely, whatever its status. */
export async function deletePreference(id) {
	const response = await axios.delete(
		generateUrl('/apps/learning/api/tutor/profile/preferences/{id}', { id }),
	)
	return response.data
}

export async function deleteMisconception(id) {
	const response = await axios.delete(
		generateUrl('/apps/learning/api/tutor/profile/misconceptions/{id}', { id }),
	)
	return response.data
}

/** @return {Promise<{deleted: {preferences: number, misconceptions: number}}>} */
export async function deleteAll() {
	const response = await axios.delete(generateUrl('/apps/learning/api/tutor/profile'))
	return response.data
}

/**
 * Course lead only: wrong options many students chose, aggregated, never per person.
 * @return {Promise<{hints: object[], thresholds: object}>}
 */
export async function getQuestionHints(courseId) {
	const response = await axios.get(
		generateUrl('/apps/learning/api/courses/{courseId}/question-hints', { courseId }),
	)
	return response.data
}
