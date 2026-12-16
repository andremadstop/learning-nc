/**
 * Question and answer texts carry their own writing direction (dir="auto"): a right-to-left text
 * in a left-to-right interface (or the other way round) otherwise put its punctuation at the
 * wrong end. Contract over Training and Exam (the live question, the feedback and the review):
 * every element that renders a question text or an answer text has dir="auto". A text after a
 * label in the interface language sits in its own element, so the label keeps its direction.
 * The same holds for the explanation and for the field a learner types an open answer into.
 */
import fs from 'fs'
import path from 'path'
import { describe, expect, it } from 'vitest'
import { parse } from '@vue/compiler-sfc'

const COMPONENTS_DIR = path.resolve(__dirname, '../../src/components')
const TEXTS = new Set([
	// the live question
	'currentQuestion.text',
	'answer.text',
	// the feedback and the review after an answer or an exam
	'lastOpenAnswer',
	"displayCorrectAnswerTexts[0] || ''",
	"displayCorrectAnswerTexts.join(', ')",
	'res.questionText',
	"res.userAnswerText || t('learning', 'Skipped')",
	'res.correctAnswerText',
	'ad.text',
	// the explanation after an answer or in the review
	'currentQuestion.explanation',
	'res.explanation',
])

/** Elements with an interpolation of one of TEXTS as a direct child. */
function textElements(node, out = []) {
	if (node.type === 1) {
		const renders = (node.children || []).some((c) => c.type === 5 && TEXTS.has(String(c.content?.content || '').trim()))
		if (renders) {
			out.push(node)
		}
	}
	for (const child of node.children || []) {
		textElements(child, out)
	}
	return out
}

function hasDirAuto(el) {
	return el.props.some((p) => p.type === 6 && p.name === 'dir' && p.value?.content === 'auto')
}

describe('question and answer texts have dir="auto"', () => {
	for (const file of ['TrainingMode.vue', 'ExamMode.vue']) {
		it(file, () => {
			const { descriptor } = parse(fs.readFileSync(path.join(COMPONENTS_DIR, file), 'utf8'))
			const elements = textElements(descriptor.template.ast)
			expect(elements.length).toBeGreaterThanOrEqual(2)
			const missing = elements.filter((el) => !hasDirAuto(el)).map((el) => `<${el.tag}> line ${el.loc.start.line}`)
			expect(missing).toEqual([])
		})

		it(`${file}: the open-answer field`, () => {
			const { descriptor } = parse(fs.readFileSync(path.join(COMPONENTS_DIR, file), 'utf8'))
			const fields = []
			const walk = (node) => {
				if (node.type === 1 && node.tag === 'textarea') fields.push(node)
				for (const child of node.children || []) walk(child)
			}
			walk(descriptor.template.ast)
			expect(fields.length).toBeGreaterThanOrEqual(1)
			expect(fields.filter((el) => !hasDirAuto(el)).map((el) => `<textarea> line ${el.loc.start.line}`)).toEqual([])
		})
	}
})
