import { ref } from 'vue'

/**
 * "Back to the tutor": set when the tutor sent the learner to another view. Module level because
 * TutorView unmounts on the route change.
 */
export const tutorReturn = ref(null)

export function setTutorReturn(sessionId) {
	tutorReturn.value = { sessionId }
}

export function clearTutorReturn() {
	tutorReturn.value = null
}

/** @return {number|null} the session id, and forgets it */
export function takeTutorReturn() {
	const id = tutorReturn.value?.sessionId ?? null
	tutorReturn.value = null
	return id
}
