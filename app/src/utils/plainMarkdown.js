/**
 * Light Markdown for question texts and explanations: a parser that only recognises markers that
 * are clearly Markdown, and two outputs built on it.
 *
 * - parseQuestionMarkdown(text) → a small tree (text, strong, em, s, code, pre) that
 *   QuestionText.vue renders as Vue nodes: never HTML, so nothing in a question is ever parsed
 *   as markup (no v-html, no sanitizer needed).
 * - stripMarkdown(text) → plain text for short previews (lists, search hits).
 *
 * Questions are often about shells, regexes and code, so the parser only takes what is clearly a
 * marker and changes nothing else: code (inline and fenced) is kept exactly, backslashes stay,
 * "> datei", "- 5", "2*2*2", "**kwargs", "src/**\/*.ts", "^[A-Z](\d+)$" and a closing "#" are
 * text, and so are "# chmod …" (root prompt), "---" (YAML) and "find -name *conf*" (glob).
 * Deliberately small: emphasis, strikethrough, inline code, fences, headings from "##" (shown
 * bold), links (http/https/mailto) and images (their alt text). No tables, no HTML, no quote or
 * list markers (they read fine as text and clash with shell syntax); line breaks and spaces are
 * kept as typed.
 */

// Private-use characters stand for parked pieces and emphasis markers while the rules run.
const OPEN = '\uE000'
const CLOSE = '\uE001'
const MARK = { strong: ['\uE010', '\uE011'], em: ['\uE012', '\uE013'], s: ['\uE014', '\uE015'] }
const CLOSER_OF = { '\uE010': 'strong', '\uE012': 'em', '\uE014': 's' }
const CLOSERS = new Set(['\uE011', '\uE013', '\uE015'])
const TOKEN = /\uE000(\d+)\uE001|[\uE010-\uE015]/g

/**
 * @typedef {{ type: 'text', text: string } | { type: 'code' | 'pre', text: string } | { type: 'link', text: string, href: string } | { type: 'strong' | 'em' | 's', children: QmdNode[] }} QmdNode
 */

/**
 * @param {unknown} text
 * @return {QmdNode[]}
 */
export function parseQuestionMarkdown(text) {
	if (text === null || text === undefined) return []
	let s = String(text)
	if (s === '') return []
	// a stray private-use character from the input must not be read as a marker
	s = s.replace(/[\uE000-\uE015]/g, '')

	const parked = []
	const park = (type, piece, href) => `${OPEN}${parked.push({ type, text: piece, href }) - 1}${CLOSE}`
	// a piece parked inside a link's label or address goes back to its text ("[`ls`](https://…)")
	const unpark = (t) => t.replace(/\uE000(\d+)\uE001/g, (_, i) => parked[Number(i)].text)
	const wrap = (kind, inner) => MARK[kind][0] + inner + MARK[kind][1]

	const out = []
	let fence = null
	let fenced = []
	for (let line of s.split(/\r?\n/)) {
		const marker = line.match(/^\s*(`{3,}|~{3,})/)
		if (fence) {
			// inside a fence: the line is code, kept as it is; the closing fence line ends the block
			if (marker && marker[1][0] === fence[0] && marker[1].length >= fence.length && /^\s*[`~]+\s*$/.test(line)) {
				out.push(park('pre', fenced.join('\n')))
				fence = null
				fenced = []
				continue
			}
			fenced.push(line)
			continue
		}
		// an opening fence is a line of its own ("```bash"): "```echo hi``` more" is inline code
		if (marker && !line.slice(line.indexOf(marker[1]) + marker[1].length).includes(marker[1][0])) { fence = marker[1]; continue }
		// inline code: the code stays, the backticks go
		line = line.replace(/(`+)(?!`)(.+?)(?<!`)\1(?!`)/g, (_, _ticks, code) => park('code', code))
		// a backslash escape is kept as written ("grep '\*'", "\d+\.\d+"), only shielded from the rules
		line = line.replace(/\\[\\`*_{}[\]()#+\-.!>~|]/g, (esc) => park('text', esc))
		// headings from "##" on: "## Title", "### Title ###" (the closing hashes only on a heading
		// line), shown bold. A single "# " is the root prompt in shell questions ("# chmod 4755 …"),
		// so it stays text; so do "---" lines (a YAML document separator is part of the question).
		const heading = line.match(/^\s{0,3}#{2,6}\s+(.*?)(?:\s+#+)?\s*$/)
		if (heading) line = heading[1] ? wrap('strong', heading[1]) : ''
		out.push(line)
	}
	// an unclosed fence: the rest is code
	if (fence) out.push(park('pre', fenced.join('\n')))
	s = out.join('\n')

	// images and links, only when the target looks like an address ("[RFC](https://…)",
	// "![topology](img.png)"); "^[A-Z](\d+)$" and "handlers[i](event)" are code. An image shows its
	// alt text (no remote image is loaded). A link to http, https or mailto becomes a link node;
	// any other target stays visible in the text, so no reference the author gave is lost.
	const target = '((?:[a-z][a-z0-9+.-]*:|/|#|\\.{1,2}/|[\\w-]+(?:\\.[\\w-]+)*\\.[a-z0-9]{2,5}(?:[/?#][^)\\s]*)?(?=\\)))[^)\\s]*)'
	s = s.replace(new RegExp(`(^|[^\\w\\]])!\\[([^\\]\\n]*)\\]\\(${target}\\)`, 'gi'), '$1$2')
	s = s.replace(new RegExp(`(^|[^\\w\\]!])\\[([^\\]\\n]+)\\]\\(${target}\\)`, 'gi'), (_, pre, label, href) =>
		pre + (/^(?:https?:|mailto:)/i.test(href) ? park('link', unpark(label), unpark(href)) : `${label} (${park('text', href)})`))
	// emphasis only around words: the marker opens before a letter, digit, quote or bracket and
	// closes after one (or after closing punctuation). So "**kwargs", "2 ** 8", "**/*.js",
	// "src/**/*.ts", "2*2*2" and "*.log" stay. Strong and strikethrough may span a line break
	// within a paragraph ("**Q#188 (PBQ) —\n… order.**").
	const open = '(?=[\\p{L}\\p{N}"\'(\\[„«\\uE000\\uE010-\\uE015])'
	const close = '(?<=[\\p{L}\\p{N}"\')\\].,;:!?“»\\uE001\\uE010-\\uE015])'
	const edge = (m) => `(?=[^\\p{L}\\p{N}_${m}]|$)`
	const before = (m) => `(^|[^\\p{L}\\p{N}_${m}])`
	const para = '((?:(?!\\n\\s*\\n)[\\s\\S])*?)'
	const line = '([^\\n]*?)'
	const apply = (re, kind) => { s = s.replace(re, (_, pre, inner) => pre + wrap(kind, inner)) }
	apply(new RegExp(`${before('*')}\\*\\*${open}${para}${close}\\*\\*${edge('*')}`, 'gu'), 'strong')
	apply(new RegExp(`${before('~')}~~${open}${para}${close}~~${edge('~')}`, 'gu'), 's')
	// a single "*" only around words with a space between: "*den Unterschied*". One word in
	// stars is a shell glob far too often ("find -name *conf*"), so it stays as typed.
	// No "*" inside and no line break: "ls /tmp/*conf* /etc/*conf*" keeps every star.
	apply(new RegExp(`${before('*')}\\*${open}([^\\n*]*?[^\\S\\n][^\\n*]*?)${close}\\*${edge('*')}`, 'gu'), 'em')
	// "__strong__" is left alone on purpose: in IT questions "__init__" is a name far more often than bold.
	apply(new RegExp(`${before('_')}_${open}${line}${close}_${edge('_')}`, 'gu'), 'em')

	return buildTree(s.trim(), parked)
}

/**
 * Turns the marked string into nodes. The markers come in pairs from the rules above; a closer
 * that does not match the innermost opener (overlapping pairs) closes nothing and is dropped.
 */
function buildTree(s, parked) {
	const root = { children: [] }
	const stack = [root]
	const top = () => stack[stack.length - 1]
	const pushText = (t) => {
		if (!t) return
		const kids = top().children
		const last = kids[kids.length - 1]
		if (last && last.type === 'text') last.text += t
		else kids.push({ type: 'text', text: t })
	}
	let at = 0
	for (const m of s.matchAll(TOKEN)) {
		pushText(s.slice(at, m.index))
		at = m.index + m[0].length
		if (m[1] !== undefined) {
			const piece = parked[Number(m[1])]
			if (piece.type === 'text') pushText(piece.text)
			else if (piece.type === 'link') top().children.push({ type: 'link', text: piece.text, href: piece.href })
			else top().children.push({ type: piece.type, text: piece.text })
		} else if (CLOSER_OF[m[0]]) {
			const node = { type: CLOSER_OF[m[0]], children: [] }
			top().children.push(node)
			stack.push(node)
		} else if (CLOSERS.has(m[0]) && stack.length > 1 && MARK[top().type][1] === m[0]) {
			stack.pop()
		}
	}
	pushText(s.slice(at))
	return root.children
}

/**
 * @param {QmdNode[]} nodes
 * @return {string}
 */
function flatten(nodes) {
	return nodes.map((n) => (n.children ? flatten(n.children) : n.text)).join('')
}

/**
 * Plain text without the markers, for short previews.
 *
 * @param {unknown} text
 * @return {string}
 */
export function stripMarkdown(text) {
	return flatten(parseQuestionMarkdown(text)).trim()
}
