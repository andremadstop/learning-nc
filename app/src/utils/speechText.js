/**
 * Text preparation for reading tutor content aloud.
 */

/** Removes Markdown markup so a speech engine does not read symbols out loud. */
export function stripMarkdown(text) {
	return String(text || '')
		.replace(/```[\s\S]*?```/g, ' ')
		.replace(/`([^`]*)`/g, '$1')
		.replace(/!\[([^\]]*)\]\([^)]*\)/g, '$1')
		.replace(/\[([^\]]*)\]\([^)]*\)/g, '$1')
		.replace(/^\s{0,3}#{1,6}\s+/gm, '')
		.replace(/^\s{0,3}>\s?/gm, '')
		.replace(/^\s*[-*+]\s+/gm, '')
		.replace(/^\s*\d+[.)]\s+/gm, '')
		.replace(/(\*\*|__)(.*?)\1/g, '$2')
		.replace(/(\*|_)(.*?)\1/g, '$2')
		.replace(/~~(.*?)~~/g, '$1')
		.replace(/\s+/g, ' ')
		.trim()
}

/** The question (and scenario and options, if shown) of a tutor card as one speech segment. */
export function cardSpeechText(card) {
	if (!card) {
		return ''
	}
	const parts = [card.scenario, card.question || card.text]
	const options = Array.isArray(card.options) ? card.options : []
	options.forEach((option, index) => {
		const label = option.key || String.fromCharCode(65 + index)
		parts.push(`${label}. ${option.text}`)
	})
	return parts.map(stripMarkdown).filter(Boolean).join('. ')
}
