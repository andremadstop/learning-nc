import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))
vi.mock('@nextcloud/router', () => ({
	generateUrl: vi.fn((url, params) => (params ? url.replace(/\{(\w+)\}/g, (_, k) => String(params[k])) : url)),
}))

import axios from '@nextcloud/axios'
import {
	getProfile, setPreference, confirmPreference, rejectPreference, deletePreference,
	deleteMisconception, deleteAll, getQuestionHints,
} from '../../src/services/TutorProfileService.js'

describe('TutorProfileService', () => {
	beforeEach(() => {
		for (const m of ['get', 'post', 'put', 'delete']) {
			axios[m].mockReset()
			axios[m].mockResolvedValue({ data: { ok: 1 } })
		}
	})

	it('reads the profile', async () => {
		await expect(getProfile()).resolves.toEqual({ ok: 1 })
		expect(axios.get).toHaveBeenCalledWith('/apps/learning/api/tutor/profile')
	})

	it('PUTs key, value and courseId (0 = all courses)', async () => {
		await setPreference({ key: 'pace', value: 'slow' })
		expect(axios.put).toHaveBeenCalledWith('/apps/learning/api/tutor/profile/preferences', { key: 'pace', value: 'slow', courseId: 0 })
		await setPreference({ key: 'pace', value: 'fast', courseId: 4 })
		expect(axios.put.mock.calls[1][1]).toEqual({ key: 'pace', value: 'fast', courseId: 4 })
	})

	it('confirm and reject are POSTs on the row', async () => {
		await confirmPreference(5)
		expect(axios.post).toHaveBeenCalledWith('/apps/learning/api/tutor/profile/preferences/5/confirm')
		await rejectPreference(5)
		expect(axios.post).toHaveBeenCalledWith('/apps/learning/api/tutor/profile/preferences/5/reject')
	})

	it('deletes are DELETEs', async () => {
		await deletePreference(5)
		expect(axios.delete).toHaveBeenCalledWith('/apps/learning/api/tutor/profile/preferences/5')
		await deleteMisconception(6)
		expect(axios.delete).toHaveBeenCalledWith('/apps/learning/api/tutor/profile/misconceptions/6')
		await deleteAll()
		expect(axios.delete).toHaveBeenCalledWith('/apps/learning/api/tutor/profile')
	})

	it('reads the question hints of a course', async () => {
		await getQuestionHints(12)
		expect(axios.get).toHaveBeenCalledWith('/apps/learning/api/courses/12/question-hints')
	})
})
