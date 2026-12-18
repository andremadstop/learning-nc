<script>
/**
 * A question text or explanation with its light Markdown shown as formatting: bold, italic,
 * strikethrough, inline code and code blocks (utils/plainMarkdown.js decides what counts).
 *
 * Rendered as Vue nodes, never as HTML: whatever a question contains stays text. Line breaks and
 * spaces are kept as typed (white-space: pre-wrap); a code block keeps every space (pre).
 */
import { h } from 'vue'
import { parseQuestionMarkdown } from '../utils/plainMarkdown.js'

const TAGS = { strong: 'strong', em: 'em', s: 's' }

function render(nodes) {
	return nodes.map((n, i) => {
		if (n.type === 'text') {
			// a code block is a block of its own: the line break that ends the line before it, and
			// the one after it, are its edges, not an empty line (the text keeps them for previews)
			let text = n.text
			if (nodes[i + 1]?.type === 'pre') text = text.replace(/\n$/, '')
			if (nodes[i - 1]?.type === 'pre') text = text.replace(/^\n/, '')
			return text
		}
		if (n.type === 'code') return h('code', { class: 'qmd-code', dir: 'ltr' }, n.text)
		if (n.type === 'pre') return h('pre', { class: 'qmd-pre', dir: 'ltr' }, h('code', n.text))
		// the parser only makes links to http, https and mailto; they open outside the app
		if (n.type === 'link') return h('a', { class: 'qmd-link', href: n.href, target: '_blank', rel: 'noopener noreferrer' }, n.text)
		return h(TAGS[n.type], render(n.children))
	})
}

export default {
	name: 'QuestionText',
	props: {
		text: { type: [String, Number], default: '' },
		tag: { type: String, default: 'span' },
	},
	computed: {
		nodes() { return parseQuestionMarkdown(this.text) },
	},
	render() {
		return h(this.tag, { class: 'qmd', dir: 'auto' }, render(this.nodes))
	},
}
</script>

<style scoped>
/* pre-wrap: line breaks and runs of spaces as typed (column output in an explanation stays aligned) */
.qmd { white-space: pre-wrap; overflow-wrap: anywhere; }
.qmd :deep(.qmd-link) { color: var(--color-primary-element); text-decoration: underline; }
/* Nextcloud's core style greys out <em>; here it is emphasis in a question: italic, full contrast */
.qmd :deep(em) { font-style: italic; color: inherit; }
.qmd :deep(.qmd-code) {
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.92em;
	padding: 0 4px;
	border-radius: 4px;
	background: var(--color-background-dark);
	white-space: pre-wrap;
}
.qmd :deep(.qmd-pre) {
	display: block;
	margin: 8px 0;
	padding: 8px 12px;
	border-radius: 6px;
	background: var(--color-background-dark);
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.92em;
	white-space: pre;
	overflow-x: auto;
	max-width: 100%;
	text-align: start;
}
</style>
