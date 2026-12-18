/**
 * Plain-text preview of a text that may contain Markdown.
 *
 * Question texts are authored (or imported) with Markdown, and a list that shows them as plain
 * text printed the markers: "**Q#188 (PBQ) — …". This removes the markers and keeps the words.
 * It returns text, never HTML: the caller interpolates it with {{ }}, so nothing is rendered.
 *
 * Questions are often about shells, regexes and code, so it only takes away what is clearly a
 * marker and changes nothing else: code (inline and fenced) is kept exactly, backslashes stay,
 * "> datei", "- 5", "2*2*2", "**kwargs" and a closing "#" are text, not Markdown here.
 * Deliberately small: emphasis, inline code, headings, links, images, rules, fences. No tables,
 * no HTML, no quote or list markers (they read fine as text and clash with shell syntax).
 */

// Parked pieces (code, escapes) sit in the private-use area while the marker rules run.
const OPEN = '\uE000'
const CLOSE = '\uE001'
const PARKED = /\uE000(\d+)\uE001/g

/**
 * @param {unknown} text
 * @return {string}
 */
export function stripMarkdown(text) {
	if (text === null || text === undefined) return ''
	let s = String(text)
	if (s === '') return ''

	const parked = []
	const park = (piece) => `${OPEN}${parked.push(piece) - 1}${CLOSE}`

	const out = []
	let fence = null
	for (let line of s.split(/\r?\n/)) {
		const marker = line.match(/^\s*(`{3,}|~{3,})/)
		if (fence) {
			// inside a fence: the line is code, kept as it is; the closing fence line goes
			if (marker && marker[1][0] === fence[0] && marker[1].length >= fence.length && /^\s*[`~]+\s*$/.test(line)) { fence = null; continue }
			out.push(park(line))
			continue
		}
		// an opening fence is a line of its own ("```bash"): "```echo hi``` more" is inline code
		if (marker && !line.slice(line.indexOf(marker[1]) + marker[1].length).includes(marker[1][0])) { fence = marker[1]; continue }
		// inline code: the code stays, the backticks go
		line = line.replace(/(`+)(?!`)(.+?)(?<!`)\1(?!`)/g, (_, _ticks, code) => park(code))
		// a backslash escape is kept as written ("grep '\*'", "\d+\.\d+"), only shielded from the rules
		line = line.replace(/\\[\\`*_{}[\]()#+\-.!>~|]/g, (esc) => park(esc))
		// horizontal rules
		if (/^\s{0,3}([-*_])(\s*\1){2,}\s*$/.test(line)) continue
		// headings: "# Title", "## Title ##" (the closing hashes only on a heading line)
		const heading = line.match(/^\s{0,3}#{1,6}\s+(.*?)(?:\s+#+)?\s*$/)
		if (heading) line = heading[1]
		out.push(line)
	}
	s = out.join('\n')

	// images and links: keep the visible text, only when the target looks like an address
	// ("[RFC](https://…)", "![topology](img.png)"); "^[A-Z](\d+)$" and "handlers[i](event)" are code
	const target = '(?:[a-z][a-z0-9+.-]*:|/|#|\\.{1,2}/|[\\w-]+(?:\\.[\\w-]+)*\\.[a-z0-9]{2,5}(?:[/?#][^)\\s]*)?(?=\\)))[^)\\s]*'
	s = s.replace(new RegExp(`(^|[^\\w\\]])!\\[([^\\]\\n]*)\\]\\(${target}\\)`, 'gi'), '$1$2')
	s = s.replace(new RegExp(`(^|[^\\w\\]!])\\[([^\\]\\n]+)\\]\\(${target}\\)`, 'gi'), '$1$2')
	// emphasis only around words: the marker opens before a letter, digit, quote or bracket and
	// closes after one (or after closing punctuation). So "**kwargs", "2 ** 8", "**/*.js",
	// "src/**/*.ts", "2*2*2" and "*.log" stay. Strong and strikethrough may span a line break
	// within a paragraph ("**Q#188 (PBQ) —\n… order.**").
	const open = '(?=[\\p{L}\\p{N}"\'(\\[„«])'
	const close = '(?<=[\\p{L}\\p{N}"\')\\].,;:!?“»])'
	const edge = (m) => `(?=[^\\p{L}\\p{N}_${m}]|$)`
	const before = (m) => `(^|[^\\p{L}\\p{N}_${m}])`
	const para = '((?:(?!\\n\\s*\\n)[\\s\\S])*?)'
	const line = '([^\\n]*?)'
	s = s.replace(new RegExp(`${before('*')}\\*\\*${open}${para}${close}\\*\\*${edge('*')}`, 'gu'), '$1$2')
	s = s.replace(new RegExp(`${before('~')}~~${open}${para}${close}~~${edge('~')}`, 'gu'), '$1$2')
	s = s.replace(new RegExp(`${before('*')}\\*${open}${line}${close}\\*${edge('*')}`, 'gu'), '$1$2')
	// "__strong__" is left alone on purpose: in IT questions "__init__" is a name far more often than bold.
	s = s.replace(new RegExp(`${before('_')}_${open}${line}${close}_${edge('_')}`, 'gu'), '$1$2')

	s = s.replace(PARKED, (_, i) => parked[Number(i)])
	return s.trim()
}
