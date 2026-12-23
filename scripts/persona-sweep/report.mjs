// persona-sweep/report.mjs — out/gamification-<mode>/findings.json → report.md + stations.json
// (stations.json: what the fresh-eyes reviewer gets, see FRESH-EYES.md).
// PERSONA_STATIONS set: the filtered run's findings-filtered.json → report-filtered.md + stations-filtered.json
// (screenshots in shots-filtered/).
import { readFileSync, writeFileSync, existsSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const OUT = join(dirname(fileURLToPath(import.meta.url)), 'out')
const state = {}
for (const line of readFileSync(process.env.PERSONA_STATE, 'utf8').split('\n')) {
	const m = line.match(/^([A-Z_]+)='(.*)'$/)
	if (m && !/PASS/.test(m[1])) state[m[1]] = m[2] // passwords never reach the report
}
const mode = state.GAMIFICATION === 'on' ? 'on' : 'off'
// PERSONA_DEVICE=iphone|iphone-se: the phone run (persona.sweep.cjs), its own folder; any phone
// layout finding fails the report (exit 1), so the run blocks a release like a red test.
const DEVICE = process.env.PERSONA_DEVICE || 'desktop'
const RUN = join(OUT, `gamification-${mode}${DEVICE === 'desktop' ? '' : '-' + DEVICE}`)
const suffix = process.env.PERSONA_STATIONS ? '-filtered' : ''
const findingsFile = join(RUN, `findings${suffix}.json`)
const stations = existsSync(findingsFile) ? JSON.parse(readFileSync(findingsFile, 'utf8')) : []
const seed = existsSync(join(OUT, 'seed.json')) ? JSON.parse(readFileSync(join(OUT, 'seed.json'), 'utf8')) : {}
const leitner = seed.modeConfig && seed.modeConfig.leitner === false ? 'off' : 'on'
const ai = seed.ai || 'off'

const KINDS = {
	http: 'App request ≥ 400',
	console: 'Console error',
	pageerror: 'Uncaught exception',
	empty: 'Empty main area',
	german: 'German text in the English UI',
	'toast-without-write': 'Success toast without a successful write request',
	'toast-despite-error': 'Success toast although a request failed',
	'error-toast': 'Error toast',
	'station-error': 'Station could not be completed',
	a11y: 'Accessibility (axe-core: contrast, critical/serious WCAG 2.1 A/AA)',
	'deep-link': 'Deep link', detector: 'Detector self-test',
	'course-missing': 'Course not in the course list', 'pool-missing': 'Pool not in the pool list',
	exam: 'Exam', certificate: 'Certificate', print: 'Print', download: 'Download', compliance: 'Compliance report',
	hover: 'Hover / focus look', layout: 'Layout', media: 'Question media',
	materials: 'Learning materials (required / optional)', 'certificate-design': 'Certificate design',
	'logo-library': 'Certificate logo library', tickets: 'Technical tickets',
	guidance: 'Next step in the course (#92)', cycle: 'Certification cycle (#84)', attempts: 'Exam attempts (#87)',
	notification: 'Notification', csv: 'CSV export', scroll: 'Scrolling', contrast: 'Contrast', 'dead-link': 'Dead link',
	'mobile-overflow': 'Phone: page scrolls sideways', 'mobile-offscreen': 'Phone: element past the screen edge',
	'mobile-clipped': 'Phone: content cut off at the side', 'mobile-truncated': 'Phone: control text does not fit',
	'mobile-tap': 'Phone: tap target under 24 × 24 px', 'mobile-zoom': 'Phone: text field under 16 px (iOS zooms in)',
}
const esc = (s) => String(s).replace(/\|/g, '\\|').replace(/\n/g, ' ')

const counts = {}
for (const s of stations) for (const f of s.findings) counts[f.kind] = (counts[f.kind] || 0) + 1
const withFindings = stations.filter((s) => s.findings.length)
const personas = [...new Set(stations.map((s) => s.persona))]

let md = `# Persona sweep — ${new Date().toISOString().slice(0, 16).replace('T', ' ')} UTC\n\n`
md += `- App snapshot: \`${state.COMMIT || '?'}\` (${state.REF || 'HEAD'}), Nextcloud 33 + PostgreSQL 16, English UI\n`
md += `- Gamification: **${mode}**, AI: ${ai}, Leitner: ${leitner} in the course, certification 75 % with two required pools, plus the optional pool \"${seed.media?.poolName || 'Question media demo'}\" (one question with hint, feedback and media, #66)${seed.media?.flow ? ` and \"${seed.media.flow.poolName}\" (two media questions in a row, #66)` : ''}\n`
if (mode === 'on') md += '- IT-course run: the AI connection points at a loopback port nothing listens on, so AI requests are expected to fail; they are listed, not hidden.\n'
md += `- Personas: ${personas.join(', ')}\n`
const toasts = stations.flatMap((s) => (s.toasts || []).map((t) => `${s.persona}: ${s.station} — ${t}`))
md += `- Stations: ${stations.length}, with findings: ${withFindings.length}, buttons clicked: ${stations.reduce((n, s) => n + (s.clicked || 0), 0)}\n`
const selfTest = stations.find((s) => s.selfTest)?.selfTest || 'not run'
md += `- Toast detector self-test: **${selfTest}**\n`
md += `- Toasts seen (all kinds): ${toasts.length}${toasts.length ? '' : ' — **the toast check saw none, so "success toast without a write request" is unproven for this run**'}\n`
const axeSelfTest = stations.find((s) => s.axeSelfTest)?.axeSelfTest || 'not run'
md += `- Accessibility (axe-core, \`#app-content\`, every station): self-test **${axeSelfTest}**\n`
md += '- The seed enrols the administrator as co-instructor of the course (a Nextcloud admin who is not a member does not see it).\n'
md += '- Destructive buttons (delete, remove, revoke, unenrol, archive, reset, generate/rotate key) and exam starts are never clicked by the generic sweep.\n\n'

md += '## Summary\n\n| Kind | Findings |\n|---|---|\n'
for (const [k, n] of Object.entries(counts).sort((a, b) => b[1] - a[1])) md += `| ${KINDS[k] || k} | ${n} |\n`
if (!Object.keys(counts).length) md += '| — | 0 |\n'

// The same finding at many stations is one problem: list each once with where it showed up.
const byDetail = new Map()
for (const s of stations) {
	for (const f of s.findings) {
		const key = `${f.kind}\u0000${f.detail}`
		if (!byDetail.has(key)) byDetail.set(key, { ...f, where: [] })
		byDetail.get(key).where.push(`${s.persona}: ${s.station}`)
	}
}
md += '\n## Findings (deduplicated)\n\n'
for (const kind of Object.keys(KINDS).concat(Object.keys(counts).filter((k) => !KINDS[k]))) {
	const items = [...byDetail.values()].filter((f) => f.kind === kind)
	if (!items.length) continue
	md += `### ${KINDS[kind] || kind} (${items.length})\n\n`
	for (const f of items) {
		const where = f.where.length > 4 ? `${f.where.slice(0, 4).join('; ')}; … (${f.where.length} stations)` : f.where.join('; ')
		md += `- ${esc(f.detail)}  \n  _at_ ${esc(where)}\n`
	}
	md += '\n'
}

const expected = new Map()
for (const s of stations) {
	for (const f of s.expected || []) {
		const key = `${f.kind}\u0000${f.detail}`
		if (!expected.has(key)) expected.set(key, { ...f, where: [] })
		expected.get(key).where.push(`${s.persona}: ${s.station}`)
	}
}
if (expected.size) {
	md += '## Expected, not counted (the app working as intended, see lib.cjs: expectedReason)\n\n'
	for (const f of expected.values()) md += `- ${KINDS[f.kind] || f.kind}: ${esc(f.detail)} — ${esc(f.reason)}  \n  _at_ ${esc(f.where.join('; '))}\n`
	md += '\n'
}

if (toasts.length) md += `## Toasts seen\n\n${toasts.map((t) => `- ${esc(t)}`).join('\n')}\n\n`
md += '## Stations\n\n| Persona | Station | URL | Clicked | Findings | Screenshot |\n|---|---|---|---|---|---|\n'
for (const s of stations) {
	md += `| ${esc(s.persona)} | ${esc(s.station)} | \`${esc(s.url)}\` | ${s.clicked || 0} | ${s.findings.length ? s.findings.map((f) => f.kind).join(', ') : '—'} | ${s.screenshot ? `shots${suffix}/${s.screenshot}` : ''} |\n`
}
writeFileSync(join(RUN, `report${suffix}.md`), md)

// Fresh-eyes input: no findings, no code paths — only what a person sees at each station.
const freshEyes = {
	run: {
		commit: state.COMMIT || '?', date: new Date().toISOString().slice(0, 10), ui_language: 'en',
		gamification: mode, ai, leitner,
		// The IT run seeds the same course title with the IT profile (every mode on): say so, or the
		// fresh-eyes reviewer judges an IT course as a mandatory training.
		course: mode === 'on'
			? 'Annual safety training (course profile "IT exam preparation": every learning mode on, certificate at 75 %)'
			: 'Annual safety training (course profile "Mandatory training with certificate", certificate at 75 %)',
	},
	stations: stations
		.filter((s) => s.screenshot && !/^Detector self-test/.test(s.station))
		.map((s) => ({ persona: s.persona, station: s.station, url: s.url, screenshot: `shots${suffix}/${s.screenshot}`, text: s.text || '' })),
}
writeFileSync(join(RUN, `stations${suffix}.json`), JSON.stringify(freshEyes, null, 2))
console.log(`report: ${stations.length} stations, ${withFindings.length} with findings → ${join(RUN, `report${suffix}.md`)}`)
if (DEVICE !== 'desktop') {
	// A station that broke off never reached its screen, so the probe never measured it: on the
	// phone that counts as a failure too (a control that a phone user cannot tap is an app bug).
	const phoneFindings = stations.flatMap((s) => s.findings).filter((f) => f.kind.startsWith('mobile-') || f.kind === 'station-error' || (f.kind === 'detector' && /PHONE PROBE/.test(f.detail)))
	const selfTest = stations.find((s) => s.phoneSelfTest)
	if (!selfTest) { console.log('phone gate: the probe self-test did not run — the phone result is unproven'); process.exitCode = 1 }
	if (phoneFindings.length) {
		const broken = phoneFindings.filter((f) => f.kind === 'station-error')
		console.log(`phone gate: ${phoneFindings.length - broken.length} phone layout findings, ${broken.length} stations that broke off (${DEVICE}) — FAIL`)
		for (const detail of new Set(phoneFindings.map((f) => `${f.kind}: ${f.detail}`))) console.log(`  ${detail.slice(0, 300)}`)
		process.exitCode = 1
	}
	else if (selfTest) console.log(`phone gate: no phone layout findings (${DEVICE}), self-test: ${selfTest.phoneSelfTest}`)
}
