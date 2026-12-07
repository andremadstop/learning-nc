import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

/**
 * API client of the AI tutor (TutorController). The server owns every rule: phase, grading,
 * scheduling and when the solution is unlocked. This client only sends what the learner did and
 * renders what comes back.
 */

/** A fresh idempotency key; the server accepts 1-59 characters of A-Z a-z 0-9 _ -. */
export function newCallId() {
	return globalThis.crypto.randomUUID()
}

/**
 * The HTTP status and error code of a failed tutor call ({ok:false, error}); status 0 when the
 * request never got an answer.
 * @param {unknown} e the rejection of an axios call
 * @return {{status: number, error: string}}
 */
export function tutorErrorInfo(e) {
	return {
		status: Number(e?.response?.status || 0),
		error: String(e?.response?.data?.error || ''),
	}
}

/** @return {Promise<object>} {available, reason?, open_session?, voice, gamification_enabled, courses} */
export async function getState() {
	const response = await axios.get(generateUrl('/apps/learning/api/tutor/state'))
	return response.data
}

/**
 * @param {{courseId?: number, poolId?: number, mode: 'walk'|'focus', focusKey?: string}} options
 * @return {Promise<{session: object}>}
 */
export async function startSession({ courseId, poolId, mode, focusKey }) {
	const response = await axios.post(
		generateUrl('/apps/learning/api/tutor/sessions'),
		{ courseId, poolId, mode, focusKey },
	)
	return response.data
}

/** @return {Promise<{session: object, progress: object, card?: object}>} */
export async function getSession(id) {
	const response = await axios.get(
		generateUrl('/apps/learning/api/tutor/sessions/{id}', { id }),
	)
	return response.data
}

/**
 * One deterministic tutor tool (next_card, check_answer, give_hint, ...).
 * `result.items` (suggest_material: {ref, kind, origin, title, detail}) and `result.ui_action`
 * (show_material, navigate: {type, label, target|view+params}) are server data: the caller must
 * pass them through normalizeMaterialItems() / normalizeUiAction() before use.
 * @return {Promise<{ok: boolean, name: string, callId: string, result: object, state: object}>}
 */
export async function callTool(id, callId, name, args) {
	const response = await axios.post(
		generateUrl('/apps/learning/api/tutor/sessions/{id}/tool', { id }),
		{ callId, name, args },
	)
	return response.data
}

/** @return {Promise<{reply: object, routed_tool?: object, state: object, rag_sources: Array}>} */
export async function sendTurn(id, { callId, message, history }) {
	const response = await axios.post(
		generateUrl('/apps/learning/api/tutor/sessions/{id}/turn', { id }),
		{ callId, message, history },
	)
	return response.data
}

/** @return {Promise<{result: {rating: number, next_review_days: number|null}, state: object}>} */
export async function selfAssess(id, verdict) {
	const response = await axios.post(
		generateUrl('/apps/learning/api/tutor/sessions/{id}/self-assess', { id }),
		{ verdict },
	)
	return response.data
}

/** @return {Promise<{summary: object}>} */
export async function endSession(id) {
	const response = await axios.post(
		generateUrl('/apps/learning/api/tutor/sessions/{id}/end', { id }),
		{},
	)
	return response.data
}

/**
 * Whether the navigation shows the tutor tab for a GET /api/tutor/state answer. Besides
 * "available" the tab stays for the two states the learner can resolve (consent given, exam
 * finished); a switched-off tutor or an unavailable AI hides it.
 * @param {object|null} state the state answer
 * @return {boolean}
 */
export function tutorTabVisible(state) {
	if (!state) {
		return false
	}
	return state.available === true || state.reason === 'consent_required' || state.reason === 'exam_active'
}
