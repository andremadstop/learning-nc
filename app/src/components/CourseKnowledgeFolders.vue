<template>
	<div v-if="isInstructor" class="course-knowledge-folders">
		<h4>{{ t('learning', 'Knowledge folders') }}</h4>
		<p class="kf-hint">
			{{ t('learning', 'These folders are used only by the AI tutor, not by VirtuProf. They are indexed in the background with your own file access. Learners see excerpts and file names, never the folder, its path or a download link. All text in the folder may be shown to learners in pieces. Excerpts are also sent to the AI provider set up for the tutor, which may be an external service.') }}
		</p>

		<div class="kf-actions">
			<NcButton variant="primary" :disabled="adding" data-test="kf-add" @click="pickFolder">
				{{ t('learning', 'Add knowledge folder') }}
			</NcButton>
			<NcButton variant="secondary" :disabled="loading" data-test="kf-refresh" @click="load()">
				{{ t('learning', 'Refresh') }}
			</NcButton>
		</div>

		<NcNoteCard v-if="error" type="error" class="kf-message" data-test="kf-error">
			{{ error }}
		</NcNoteCard>

		<div v-if="loading && folders.length === 0" class="kf-loading">
			<NcLoadingIcon :size="28" />
		</div>
		<p v-else-if="folders.length === 0" class="kf-empty">
			{{ t('learning', 'No knowledge folders yet.') }}
		</p>
		<ul v-else class="kf-list">
			<li v-for="folder in folders" :key="folder.id" class="kf-item" data-test="kf-item">
				<div class="kf-main">
					<strong class="kf-name">{{ folder.folder_name }}</strong>
					<span class="kf-badge" :class="'kf-badge--' + folder.status" data-test="kf-status">{{ statusLabel(folder.status) }}</span>
				</div>
				<div class="kf-meta">
					<span>{{ folder.owner_display_name }}</span>
					<span data-test="kf-counts">{{ t('learning', '{chunks} chunks from {files} files', { chunks: folder.chunk_count, files: folder.file_count }) }}<template v-if="folder.skipped_count > 0"> {{ t('learning', '({skipped} skipped)', { skipped: folder.skipped_count }) }}</template></span>
					<span data-test="kf-last">{{ folder.last_indexed_at ? t('learning', 'Last indexed {when}', { when: relative(folder.last_indexed_at) }) : t('learning', 'Not indexed yet') }}</span>
				</div>
				<p v-if="folder.error_code" class="kf-code" data-test="kf-code">
					{{ errorCodeText(folder.error_code) }}
				</p>
				<div class="kf-buttons">
					<NcButton
						variant="secondary"
						:disabled="folder.status === 'indexing' || busy[folder.id]"
						data-test="kf-reindex"
						@click="reindex(folder)">
						{{ t('learning', 'Re-index') }}
					</NcButton>
					<NcButton
						variant="error"
						:disabled="busy[folder.id]"
						data-test="kf-remove"
						@click="remove(folder)">
						{{ t('learning', 'Remove') }}
					</NcButton>
				</div>
			</li>
		</ul>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { formatRelativeTime } from '../utils/relativeTime.js'

export const POLL_MS = 15000
export const POLL_MAX_MS = 10 * 60 * 1000

export default {
	name: 'CourseKnowledgeFolders',
	components: { NcButton, NcLoadingIcon, NcNoteCard },

	props: {
		courseId: { type: Number, required: true },
		isInstructor: { type: Boolean, default: false },
	},

	data() {
		return {
			folders: [],
			loading: false,
			adding: false,
			error: null,
			busy: {},
			pollTimer: null,
			pollStartedAt: 0,
		}
	},

	mounted() {
		if (this.isInstructor) {
			this.load()
		}
	},

	created() {
		// not reactive on purpose: a GET that resolves after unmount must not restart the timer
		this.unmounted = false
	},

	beforeUnmount() {
		this.unmounted = true
		this.stopPolling()
	},

	methods: {
		t,

		baseUrl() {
			return generateUrl('/apps/learning/api/courses/{courseId}/knowledge-folders', { courseId: this.courseId })
		},

		async load(polled = false) {
			if (this.unmounted) {
				return
			}
			this.loading = true
			try {
				const response = await axios.get(this.baseUrl())
				this.folders = Array.isArray(response.data?.folders) ? response.data.folders : []
				this.error = null
			} catch (e) {
				this.error = this.errorText(e, t('learning', 'Knowledge folders could not be loaded.'))
			} finally {
				this.loading = false
			}
			this.syncPolling(polled)
		},

		isPending() {
			return this.folders.some((f) => f.status === 'queued' || f.status === 'indexing')
		},

		// 15 s while something is queued or indexing, for 10 minutes at most; "Refresh" and every
		// action start a new window.
		syncPolling(polled = false) {
			if (this.unmounted || !this.isPending()) {
				this.stopPolling()
				return
			}
			if (this.pollTimer === null) {
				this.pollStartedAt = Date.now()
				this.pollTimer = setInterval(() => {
					if (Date.now() - this.pollStartedAt >= POLL_MAX_MS) {
						this.stopPolling()
						return
					}
					this.load(true)
				}, POLL_MS)
			} else if (!polled) {
				// a fresh user action restarts the window, a poll does not
				this.pollStartedAt = Date.now()
			}
		},

		stopPolling() {
			if (this.pollTimer !== null) {
				clearInterval(this.pollTimer)
				this.pollTimer = null
			}
		},

		async pickFolder() {
			let fileId = null
			try {
				// loaded on demand: the dialogs bundle is only needed once someone picks
				const { getFilePickerBuilder } = await import('@nextcloud/dialogs')
				const picker = getFilePickerBuilder(t('learning', 'Choose knowledge folder'))
					.setMultiSelect(false)
					.allowDirectories(true)
					.setMimeTypeFilter(['httpd/unix-directory'])
					.setButtonFactory((selected) => {
						const node = selected.length === 1 ? selected[0] : null
						return [{
							label: t('learning', 'Use this folder'),
							variant: 'primary',
							// exactly one folder, never the home folder: the current directory has no file id
							disabled: !node || !node.path || node.path === '/',
							callback: (nodes) => {
								fileId = nodes[0]?.fileid ?? null
							},
						}]
					})
					.build()
				await picker.pickNodes()
			} catch (e) {
				// closed without choosing
				return
			}
			const id = Number(fileId)
			if (!Number.isInteger(id) || id <= 0) {
				return
			}
			await this.create(id)
		},

		async create(fileId) {
			this.adding = true
			this.error = null
			try {
				// only the file id; the server never reads a path
				const url = generateUrl('/apps/learning/api/courses/{courseId}/knowledge-folders', { courseId: this.courseId })
				await axios.post(url, { fileId })
				await this.load()
			} catch (e) {
				this.error = this.errorText(e, t('learning', 'The folder could not be added.'))
			} finally {
				this.adding = false
			}
		},

		async reindex(folder) {
			this.busy = { ...this.busy, [folder.id]: true }
			this.error = null
			try {
				const url = generateUrl('/apps/learning/api/courses/{courseId}/knowledge-folders/{folderId}/reindex', {
					courseId: this.courseId, folderId: folder.id,
				})
				await axios.post(url)
				await this.load()
			} catch (e) {
				this.error = this.errorText(e, t('learning', 'Re-indexing could not be started.'))
			} finally {
				this.busy = { ...this.busy, [folder.id]: false }
			}
		},

		async remove(folder) {
			if (!window.confirm(t('learning', 'Remove "{name}"? The tutor will stop using its content immediately.', { name: folder.folder_name }, undefined, { escape: false, sanitize: false }))) {
				return
			}
			this.busy = { ...this.busy, [folder.id]: true }
			this.error = null
			try {
				const url = generateUrl('/apps/learning/api/courses/{courseId}/knowledge-folders/{folderId}', {
					courseId: this.courseId, folderId: folder.id,
				})
				await axios.delete(url)
				this.folders = this.folders.filter((f) => f.id !== folder.id)
				this.syncPolling()
			} catch (e) {
				this.error = this.errorText(e, t('learning', 'The folder could not be removed.'))
			} finally {
				this.busy = { ...this.busy, [folder.id]: false }
			}
		},

		relative(ts) {
			return formatRelativeTime(ts)
		},

		statusLabel(status) {
			switch (status) {
			case 'queued': return t('learning', 'Queued')
			case 'indexing': return t('learning', 'Indexing')
			case 'ok': return t('learning', 'Ready')
			case 'error': return t('learning', 'Error')
			default: return String(status)
			}
		},

		errorCodeText(code) {
			switch (code) {
			case 'access_lost': return t('learning', 'The lead no longer has access to this folder.')
			case 'owner_not_lead': return t('learning', 'The owner is no longer a lead of this course.')
			case 'owner_missing': return t('learning', 'The owner account no longer exists.')
			case 'index_failed': return t('learning', 'Indexing failed, it will be retried.')
			case 'truncated': return t('learning', 'Limits reached, the folder is only partially indexed.')
			case 'no_text': return t('learning', 'No readable text found.')
			case 'pdf_unavailable': return t('learning', 'PDFs need pdftotext on the server.')
			case 'writable_by_others': return t('learning', 'This folder, a file in it or its owner is not limited to course leads: someone else can edit it, or it is not your own (shared with you, a group folder or an external storage). Choose a folder of your own that is not shared with edit rights.')
			default: return t('learning', 'Unexpected state of this folder.')
			}
		},

		errorText(e, fallback) {
			const status = e?.response?.status
			const data = e?.response?.data
			const code = typeof data?.error === 'string' ? data.error : (typeof data?.code === 'string' ? data.code : null)
			if (status === 429) return t('learning', 'Too many requests. Please wait a moment.')
			switch (code) {
			case 'folder_not_found': return t('learning', 'This folder was not found or you cannot read it.')
			case 'already_assigned': return t('learning', 'This folder is already assigned to the course.')
			case 'limit_reached': return t('learning', 'The limit of knowledge folders for this course is reached.')
			case 'home_folder': return t('learning', 'Choose a folder inside your files, not the home folder.')
			case 'invalid_file_id': return t('learning', 'The selected folder is invalid.')
			case 'writable_by_others': return t('learning', 'This folder, a file in it or its owner is not limited to course leads: someone else can edit it, or it is not your own (shared with you, a group folder or an external storage). Choose a folder of your own that is not shared with edit rights.')
			default: return fallback
			}
		},
	},
}
</script>

<style scoped>
.course-knowledge-folders {
	padding: 16px 0;
}

.kf-hint,
.kf-empty,
.kf-meta {
	color: var(--color-text-maxcontrast, #767676);
}

.kf-actions,
.kf-buttons {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin: 12px 0;
}

.kf-list {
	list-style: none;
	margin: 0;
	padding: 0;
}

.kf-item {
	padding: 12px 0;
	border-bottom: 1px solid var(--color-border, #ededed);
}

.kf-main {
	display: flex;
	align-items: center;
	gap: 8px;
	flex-wrap: wrap;
}

.kf-name {
	word-break: break-word;
}

.kf-meta {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 16px;
	font-size: 13px;
	margin-top: 4px;
}

.kf-code {
	margin: 6px 0 0;
	font-size: 13px;
}

.kf-badge {
	padding: 2px 8px;
	border-radius: var(--border-radius-pill, 12px);
	font-size: 12px;
	background: var(--color-background-dark, #ededed);
}

.kf-badge--ok {
	background: var(--color-success, #2d7b41);
	color: #fff;
}

.kf-badge--error {
	background: var(--color-error, #c9302c);
	color: #fff;
}
</style>
