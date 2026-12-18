// Phone layout probe for the persona sweep (PERSONA_DEVICE=iphone|iphone-se).
//
// Why: the sweep clicked every station on a 1400 × 900 desktop only. On an iPhone the same pages
// had sub-tabs cut to "Werkze…", toolbar buttons cut to "Im…", question text running off the right
// edge (Andre, 2026-12-17, screenshots of the home cloud). None of the gates could see that. This
// probe measures what a person sees as broken on a phone, in the browser, per station:
//
//   mobile-overflow  the page scrolls sideways (document wider than the screen)
//   mobile-offscreen a visible element of the app sticks out past the right or left edge, and no
//                    sideways scroll container of the app holds it (a deliberate swipe strip is fine)
//   mobile-clipped   an element is cut off by an ancestor that hides overflow
//   mobile-truncated the text of a control (button, tab, link, chip, label) does not fit: cut with
//                    an ellipsis, clipped, or spilling out of its box
//   mobile-tap       an interactive control is smaller than 24 × 24 px (WCAG 2.2 AA 2.5.8; Apple
//                    asks for 44, which is reported in the station's text, not counted)
//   mobile-zoom      a text field with a font below 16 px: iOS zooms the page in when it is tapped
//
// probe() runs inside the page (page.evaluate), so it may only use what it is given.

/** @param {{ root: string, max: number }} opts */
function probe(opts) {
	// A file the browser shows by itself (a PDF, a CSV as text) has no layout of the app to measure.
	if (document.contentType && !/html/i.test(document.contentType)) return { findings: [], viewport: window.innerWidth, small44: 0, notHtml: document.contentType }
	const vw = document.documentElement.clientWidth || window.innerWidth
	const out = []
	const seen = new Set()
	const add = (kind, el, detail) => {
		const key = kind + '\u0000' + detail
		if (seen.has(key) || out.length >= opts.max) return
		seen.add(key)
		out.push({ kind, detail })
	}
	const visible = (el) => {
		if (!el || !el.getClientRects().length) return false
		const s = getComputedStyle(el)
		if (s.visibility === 'hidden' || s.display === 'none' || Number(s.opacity) <= 0.05) return false
		const r = el.getBoundingClientRect()
		return r.width > 0 && r.height > 0
	}
	// Screen readers only (.hidden-visually, sr-only): 1 px boxes clipped on purpose.
	const srOnly = (el) => {
		const s = getComputedStyle(el)
		const r = el.getBoundingClientRect()
		return (r.width <= 1 && r.height <= 1) || (s.position === 'absolute' && (s.clip === 'rect(0px, 0px, 0px, 0px)' || s.clipPath === 'inset(50%)'))
			|| el.classList.contains('hidden-visually') || r.right < -1000 || r.left > 5000
	}
	const label = (el) => (el.getAttribute('aria-label') || el.innerText || el.textContent || el.getAttribute('title') || el.getAttribute('placeholder') || '')
		.replace(/\s+/g, ' ').trim().slice(0, 60)
	const describe = (el) => {
		const cls = [...el.classList].filter((c) => !/^(v-|data-v)/.test(c)).slice(0, 2).map((c) => '.' + c).join('')
		const text = label(el)
		return `<${el.tagName.toLowerCase()}${cls}>${text ? ` "${text}"` : ''}`
	}
	const scrollsX = (el) => {
		const ox = getComputedStyle(el).overflowX
		return (ox === 'auto' || ox === 'scroll') && el.scrollWidth > el.clientWidth + 1
	}
	// A sideways scroll container is only a design when it says so: a tab strip, a wrapper around a
	// table, code, or a container marked data-scroll-x. overflow-y:auto makes overflow-x compute to
	// auto as well, so "it can scroll sideways" alone would excuse every vertical panel whose
	// content runs past the right edge (Andre's pool editor, 2026-12-17).
	const swipeStrip = (el) => el.matches('[role=tablist], [data-scroll-x], pre, code') || !!el.querySelector(':scope > table, :scope > * > table')
	const hidesX = (el) => {
		const ox = getComputedStyle(el).overflowX
		return ox === 'hidden' || ox === 'clip'
	}

	const root = document.querySelector(opts.root) || document.body
	// Name what makes a container too wide: the outermost descendants whose right edge passes the
	// container's (a container's own message alone does not say where to look).
	const culprits = (box) => {
		const edge = box.getBoundingClientRect().left + box.clientWidth + 1
		const found = []
		const beyond = [] // wholly right of the edge: the culprit when nothing straddles it
		for (const el of box.querySelectorAll('*')) {
			if (found.length >= 3) break
			if (el.closest('svg') || !visible(el) || srOnly(el)) continue
			const r = el.getBoundingClientRect()
			if (r.right > edge && r.left < edge && !found.some((f) => f.contains(el))) found.push(el)
			else if (r.left >= edge && beyond.length < 3 && !beyond.some((f) => f.contains(el))) beyond.push(el)
		}
		if (!found.length) found.push(...beyond)
		return found.length ? ` (too wide: ${found.map((el) => `${describe(el)} to ${Math.round(el.getBoundingClientRect().right)} px`).join('; ')})` : ''
	}

	// 1. sideways scrolling: the document, or Nextcloud's own scroll containers around the app
	// (#content, #app-content scroll vertically, so their overflow-x computes to auto as well and
	// a too wide child makes them scroll sideways without the document growing).
	const docW = Math.max(document.documentElement.scrollWidth, document.body ? document.body.scrollWidth : 0)
	if (docW > vw + 1) add('mobile-overflow', document.documentElement, `the page is ${docW} px wide on a ${vw} px screen (sideways scrolling)`)
	else {
		for (let a = root; a && a !== document.documentElement; a = a.parentElement) {
			if (scrollsX(a)) { add('mobile-overflow', a, `${describe(a)} scrolls sideways: ${a.scrollWidth} px content in ${a.clientWidth} px${culprits(a)}`); break }
		}
	}

	const all = [...root.querySelectorAll('*')].filter((el) => !el.closest('svg') && visible(el) && !srOnly(el))
	const reported = new Set()
	for (const el of all) {
		const r = el.getBoundingClientRect()
		// 2./3. outside the screen, or cut off by an ancestor that hides overflow
		// Entirely outside the screen is an off-canvas drawer (closed navigation, a sidebar slid away),
		// not content cut off; decoration (aria-hidden, no pointer events, no text) does not count.
		const offCanvas = r.left >= vw - 1 || r.right <= 1
		const decoration = el.closest('[aria-hidden=true]') || (getComputedStyle(el).pointerEvents === 'none' && !el.textContent.trim())
		if (!offCanvas && !decoration && (r.right > vw + 1 || r.left < -1)) {
			// A deliberate swipe strip is a scroll container INSIDE the app area. The app area and
			// Nextcloud's containers around it scroll vertically; holding a too wide child there is
			// the defect, not a design.
			let holder = null
			let clipper = null
			for (let a = el.parentElement; a && a !== document.documentElement; a = a.parentElement) {
				const inside = root.contains(a) && a !== root
				if (inside && scrollsX(a) && swipeStrip(a)) { holder = a; break }
				if (inside && scrollsX(a)) { add('mobile-overflow', a, `${describe(a)} scrolls sideways: ${a.scrollWidth} px content in ${a.clientWidth} px`); holder = a; break }
				if ((hidesX(a) || (!inside && scrollsX(a))) && !clipper) clipper = a
			}
			// Only the outermost offender per branch: its children stick out because it does.
			const parentOff = [...reported].some((p) => p.contains(el))
			if (!holder && !parentOff) {
				reported.add(el)
				if (clipper) {
					const cr = clipper.getBoundingClientRect()
					if (r.right > Math.min(cr.right, vw) + 1 || r.left < Math.max(cr.left, 0) - 1) add('mobile-clipped', el, `${describe(el)} is cut off at the side (${Math.round(r.left)}–${Math.round(r.right)} px, visible ${Math.round(cr.left)}–${Math.round(cr.right)} px)`)
				} else {
					add('mobile-offscreen', el, `${describe(el)} reaches ${Math.round(r.left)}–${Math.round(r.right)} px on a ${vw} px screen`)
				}
			}
		}
	}

	// 4. control text that does not fit its box
	// chip/badge/tag/pill as a word of a class name (BEM parts count: "lnc-pill", "tag-chip__x"),
	// not as letters inside one: [class*=tag] also hit "qmedia__stage".
	const chipWord = /(^|[-_])(chip|badge|tag|pill)s?($|[-_])/
	const controls = [...root.querySelectorAll('button, [role=tab], [role=button], a, label, .button-vue__text, .button-vue__wrapper')]
		.concat([...root.querySelectorAll('[class]')].filter((el) => [...el.classList].some((c) => chipWord.test(c))))
	const textBoxes = new Set()
	for (const c of controls) {
		if (!visible(c) || srOnly(c)) continue
		// the element itself and its direct text holders (NcButton puts the text in a span)
		textBoxes.add(c)
		for (const t of c.querySelectorAll('span, div')) if (t.children.length === 0 && t.textContent.trim()) textBoxes.add(t)
	}
	const truncatedControls = new Set()
	for (const el of textBoxes) {
		if (!visible(el) || srOnly(el) || !el.textContent.trim()) continue
		const control = el.closest('button, [role=tab], [role=button], a, label') || el
		if (truncatedControls.has(control)) continue
		const s = getComputedStyle(el)
		const overW = el.scrollWidth - el.clientWidth
		if (overW <= 1 || el.clientWidth === 0) continue
		// a scroll container is allowed to scroll (a tab strip that swipes)
		if (s.overflowX === 'auto' || s.overflowX === 'scroll') continue
		truncatedControls.add(control)
		const how = s.textOverflow === 'ellipsis' ? 'cut with "…"' : (s.overflowX === 'hidden' || s.overflowX === 'clip') ? 'clipped' : 'spills out of its box'
		add('mobile-truncated', control, `${describe(control)}: text ${how} (${el.scrollWidth} px text in ${el.clientWidth} px)`)
	}

	// 5. tap targets
	const small44 = []
	for (const el of root.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea, [role=tab], [role=button], [role=checkbox], [role=radio], [role=switch]')) {
		if (!visible(el) || srOnly(el) || el.disabled) continue
		const r = el.getBoundingClientRect()
		// a link inside running text is exempt (WCAG 2.5.8 inline exception)
		if (el.tagName === 'A' && getComputedStyle(el).display === 'inline' && el.parentElement && /^(P|LI|SPAN|TD|DD)$/.test(el.parentElement.tagName)) continue
		// a checkbox or radio whose label is the target (NcCheckboxRadioSwitch hides the input)
		if ((el.type === 'checkbox' || el.type === 'radio') && el.closest('label')) continue
		if (r.width < 24 || r.height < 24) add('mobile-tap', el, `${describe(el)} is ${Math.round(r.width)} × ${Math.round(r.height)} px (minimum 24 × 24)`)
		else if (r.width < 44 || r.height < 44) small44.push(describe(el))
	}

	// 6. iOS zooms into a field with a font below 16 px
	for (const el of root.querySelectorAll('input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=range]):not([type=file]), textarea, select, [contenteditable=true]')) {
		if (!visible(el) || srOnly(el) || el.disabled || el.readOnly) continue
		const fs = parseFloat(getComputedStyle(el).fontSize)
		if (fs < 16) add('mobile-zoom', el, `${describe(el)} has a ${fs} px font: iOS zooms the page when it is tapped (needs 16 px)`)
	}

	return { findings: out, viewport: vw, small44: small44.length }
}

/**
 * Self-test fixture: one of each defect, inside the app area, so that a probe that measures
 * nothing fails loudly instead of reporting a clean phone layout. Returns the ids to remove.
 */
function plantDefects(rootSel) {
	const root = document.querySelector(rootSel) || document.body
	const box = document.createElement('div')
	box.id = 'persona-mobile-selftest'
	box.innerHTML = [
		'<button style="width:90px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">Selftest ellipsis button label</button>',
		'<div style="width:2000px;height:30px">Selftest wide block</div>',
		'<div style="overflow:hidden;width:120px"><span style="display:inline-block;width:900px;white-space:nowrap">Selftest clipped</span></div>',
		'<input type="text" placeholder="Selftest small font" style="font-size:12px">',
		'<button style="width:16px;height:16px;padding:0;min-height:0;min-width:0">x</button>',
		// a vertical panel whose content runs past the right edge: must be reported
		'<div style="height:80px;overflow-y:auto;width:200px"><p style="width:900px;margin:0">Selftest panel overflow</p><p>more</p><p>more</p><p>more</p></div>',
		// an off-canvas drawer and a tab strip that swipes: must NOT be reported
		'<nav style="position:fixed;top:0;left:100vw;width:300px;height:100px">Selftest drawer</nav>',
		'<div role="tablist" style="display:flex;overflow-x:auto;width:200px"><button role="tab" style="flex:0 0 300px;min-height:44px">Selftest swipe tab</button></div>',
	].join('')
	root.prepend(box)
	return 'persona-mobile-selftest'
}

const KINDS = ['mobile-overflow', 'mobile-offscreen', 'mobile-clipped', 'mobile-truncated', 'mobile-tap', 'mobile-zoom']

/** Which of the planted defects the probe did not report (empty = the probe works). */
function selfTestMisses(findings) {
	const has = (kind, needle) => findings.some((f) => f.kind === kind && f.detail.includes(needle))
	const misses = []
	if (!findings.some((f) => f.kind === 'mobile-overflow')) misses.push('sideways page scroll')
	if (!has('mobile-truncated', 'Selftest ellipsis')) misses.push('button text cut with an ellipsis')
	if (!has('mobile-offscreen', 'Selftest wide') && !has('mobile-clipped', 'Selftest wide')) misses.push('block wider than the screen')
	if (!has('mobile-clipped', 'Selftest clipped')) misses.push('content clipped by overflow:hidden')
	if (!has('mobile-zoom', 'Selftest small font')) misses.push('12 px text field')
	if (!findings.some((f) => f.kind === 'mobile-tap' && /16 × 16/.test(f.detail))) misses.push('16 × 16 px button')
	if (!findings.some((f) => f.kind === 'mobile-overflow' && /scrolls sideways/.test(f.detail) && /<div>/.test(f.detail) && !/app-content/.test(f.detail))) misses.push('vertical panel with content past its right edge')
	if (findings.some((f) => /Selftest drawer|Selftest swipe tab/.test(f.detail))) misses.push('OVER-REPORTS: off-canvas drawer or swipe tab strip reported')
	return misses
}

const DEVICES = {
	// Playwright's own descriptors would pull in the full devices table; the values that matter:
	iphone: { name: 'iPhone 15 (390 × 844)', viewport: { width: 390, height: 844 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true,
		userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1' },
	'iphone-se': { name: 'iPhone SE (375 × 667)', viewport: { width: 375, height: 667 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true,
		userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1' },
}

module.exports = { probe, plantDefects, selfTestMisses, KINDS, DEVICES }
