/**
 * Finding 212: the duel shows names from the server's name rule and invites by a reference; login
 * ids are not part of the answers any more.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.hoisted(() => {
	globalThis.t = (_app, text, vars = {}) => String(text).replace(/\{(\w+)\}/g, (match, key) => vars[key] ?? match)
	globalThis.n = (_app, s, p, c) => (c === 1 ? s : p)
})

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))

import axios from '@nextcloud/axios'
import DuelMode from '../../src/components/DuelMode.vue'
import VirtuProf from '../../src/components/VirtuProf.vue'
import { analyzeJsonImport } from '../../src/utils/importPreview.js'

describe('duel names (finding 212)', () => {
	beforeEach(() => vi.clearAllMocks())

	it('invites by participant_ref', async () => {
		axios.post.mockResolvedValue({ data: { code: 'X', state: { code: 'X' } } })
		const vm = {
			...DuelMode.methods,
			selectedPoolId: 3, numQuestions: 5, courseId: 7, selectedOpponentRef: '104',
			resetRoundState() {}, emitVirtuProf() {}, startPolling() {},
		}
		await vm.createDuel()
		expect(axios.post).toHaveBeenCalledWith('/apps/learning/api/duel-invites', { poolId: 3, numQuestions: 5, courseId: 7, inviteeRef: '104' })
	})

	it('takes the opponent from the name field', () => {
		expect(DuelMode.computed.opponentName.call({ duelState: { opponent_name: 'M. M.' } })).toBe('M. M.')
		expect(DuelMode.computed.opponentName.call({ duelState: { opponent_name: null } })).toBeNull()
	})

	it('invitation cards name the partner', () => {
		const vt = (text, vars = {}) => text.replace(/\{(\w+)\}/g, (_, key) => vars[key])
		const ctx = { vt, inviteStatusLabel: () => 'Open' }
		const card = (direction) => VirtuProf.methods.mapInviteCard.call(ctx, { id: 1, direction, partner_name: 'M. M.' })
		expect(card('incoming').title).toBe('Challenge from M. M.')
		expect(card('outgoing').title).toBe('Challenge to M. M.')
	})
})

describe('import into an open pool (finding 203)', () => {
	const file = (meta) => JSON.stringify({ _meta: { format: 'learning-pool/2', ...meta }, name: 'P', questions: [{ text: 'A?', type: 'single', answers: [{ text: 'x', is_correct: true }, { text: 'y', is_correct: false }] }] })

	it('names the images and audio the export left out before anything is saved', () => {
		const [warning] = analyzeJsonImport(file({ omitted_images: 12, omitted_audio: 1 })).warnings
		expect(warning).toContain('12')
		expect(warning).not.toContain('%')
		expect(analyzeJsonImport(file({ omitted_images: 0 })).warnings).toEqual([])
		expect(analyzeJsonImport(file({ omitted_images: '3' })).warnings).toEqual([])
	})
})
