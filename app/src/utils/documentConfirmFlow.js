/**
 * "Open, then confirm" for a required document (GitHub #75, #86), shared by the learning
 * materials of courses and notices. Pure: the component passes in what it knows.
 */

/**
 * Whether the confirmation still waits for an open of this version (the course asks for it).
 *
 * @param {{sourceType: string, openRequired?: boolean, opened?: boolean}} item - the normalised row
 * @param {boolean} completed - the item is confirmed already
 * @return {boolean}
 */
export function needsOpen(item, completed) {
	return item?.sourceType === 'document' && item.openRequired === true && item.opened !== true && completed !== true
}

/**
 * The id of the hint that says why "confirm" is not possible yet, for aria-describedby.
 *
 * @param {{id: number, sourceType: string, openRequired?: boolean, opened?: boolean}} item - the normalised row
 * @param {{completed: boolean, hasUrl: boolean, previewsAsStudent: boolean}} state - what the component knows
 * @return {string|undefined}
 */
export function confirmDescribedBy(item, { completed, hasUrl, previewsAsStudent }) {
	if (completed) {
		return undefined
	}
	if (!hasUrl) {
		return 'document-unavailable-' + item.id
	}
	return needsOpen(item, completed) && !previewsAsStudent ? 'document-open-first-' + item.id : undefined
}

/**
 * Whether a click on "confirm" may be sent at all (the server decides the rest).
 *
 * @param {{sourceType: string}} item - the normalised row
 * @param {{completed: boolean, hasUrl: boolean, previewsAsStudent: boolean}} state - what the component knows
 * @return {boolean}
 */
export function maySendConfirm(item, { completed, hasUrl, previewsAsStudent }) {
	return item?.sourceType === 'document' && !completed && !previewsAsStudent && hasUrl
}

/**
 * Whether the server's answer to document-read means "confirmed" (a 200 without completed:false).
 *
 * @param {object|undefined} data - the response body
 * @return {boolean}
 */
export function confirmedByResponse(data) {
	return data?.completed !== false
}

/**
 * What a failed confirmation means: 'not_opened' (open the document first, read the states
 * again), 'unavailable' (the file cannot be read, nothing was recorded) or 'failed'.
 *
 * @param {object} error - the axios error
 * @return {'not_opened'|'unavailable'|'failed'}
 */
export function confirmFailure(error) {
	const code = error?.response?.status === 409 ? error.response.data?.code : null
	if (code === 'document_not_opened') return 'not_opened'
	if (code === 'document_unavailable') return 'unavailable'
	return 'failed'
}
