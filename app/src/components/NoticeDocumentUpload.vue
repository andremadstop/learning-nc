<template>
	<section class="notice-docs" data-test="notice-documents">
		<h4 class="notice-docs__heading">
			{{ t('learning', 'Dokumente des Aushangs') }}
		</h4>

		<!-- New document: PDF or Markdown, stored in the owner's files, required for everyone. -->
		<form class="notice-docs__upload" data-test="notice-upload" @submit.prevent="upload">
			<label class="notice-docs__field">
				<span class="notice-docs__label">{{ t('learning', 'Datei (PDF oder Markdown)') }}</span>
				<input
					ref="uploadFile"
					type="file"
					accept=".pdf,.md"
					data-test="notice-upload-file"
					@change="onUploadFile">
			</label>
			<label class="notice-docs__field">
				<span class="notice-docs__label">{{ t('learning', 'Titel (optional)') }}</span>
				<input v-model="uploadTitle" type="text" maxlength="255" data-test="notice-upload-title">
			</label>
			<NcButton type="submit" variant="primary" :disabled="!uploadFile || busy" data-test="notice-upload-submit">
				{{ t('learning', 'Dokument hochladen') }}
			</NcButton>
		</form>
		<p v-if="error" class="notice-docs__error" role="alert" data-test="notice-docs-error">
			{{ error }}
		</p>

		<p v-if="documents.length === 0" class="notice-docs__empty" data-test="notice-docs-empty">
			{{ t('learning', 'Noch kein Dokument hochgeladen.') }}
		</p>
		<ul v-else class="notice-docs__list">
			<li
				v-for="doc in documents"
				:key="doc.document_id"
				class="notice-docs__item"
				:data-test="'notice-doc-' + doc.document_id">
				<div class="notice-docs__item-head">
					<span class="notice-docs__title">{{ doc.title }}</span>
					<span class="notice-docs__version" :data-test="'notice-doc-version-' + doc.document_id">
						{{ t('learning', 'Version {n} vom {date}', { n: doc.version.version_no, date: formatDate(doc.version.published_at) }) }}
					</span>
					<span class="notice-docs__sha" :title="doc.version.content_sha256">SHA-256 {{ shortSha(doc.version.content_sha256) }}</span>
				</div>
				<p v-if="doc.downloadable === false" class="notice-docs__error" :data-test="'notice-doc-unavailable-' + doc.document_id">
					{{ t('learning', 'Die Datei kann gerade nicht geöffnet werden. Lade sie als neue Version wieder hoch.') }}
				</p>
				<div class="notice-docs__actions">
					<NcButton type="button"
						variant="secondary"
						:aria-expanded="openForm === doc.document_id ? 'true' : 'false'"
						:data-test="'notice-new-version-' + doc.document_id"
						@click="toggleForm(doc)">
						{{ t('learning', 'Neue Version hochladen') }}
					</NcButton>
					<NcButton type="button"
						variant="tertiary"
						:aria-expanded="openHistory === doc.document_id ? 'true' : 'false'"
						:data-test="'notice-history-toggle-' + doc.document_id"
						@click="toggleHistory(doc)">
						{{ openHistory === doc.document_id ? t('learning', 'Versionen ausblenden') : t('learning', 'Versionen anzeigen') }}
					</NcButton>
				</div>

				<form
					v-if="openForm === doc.document_id"
					class="notice-docs__version-form"
					:data-test="'notice-version-form-' + doc.document_id"
					@submit.prevent="publishVersion(doc, 'new_file')">
					<label class="notice-docs__field">
						<span class="notice-docs__label">{{ t('learning', 'Neue Datei') }}</span>
						<input
							type="file"
							:accept="acceptFor(doc)"
							:data-test="'notice-version-file-' + doc.document_id"
							@change="onVersionFile">
					</label>
					<label class="notice-docs__field">
						<span class="notice-docs__label">{{ t('learning', 'Was ist neu? (optional)') }}</span>
						<textarea v-model="versionNote" rows="3" maxlength="2000" :data-test="'notice-version-note-' + doc.document_id" />
					</label>
					<p v-if="reconfirmWarning" class="notice-docs__warning" :data-test="'notice-version-warning-' + doc.document_id">
						{{ reconfirmWarning }}
					</p>
					<!-- 409 identical: the same bytes again; offer to ask everyone to confirm again instead -->
					<div v-if="identical" class="notice-docs__identical" :data-test="'notice-version-identical-' + doc.document_id">
						<p>{{ t('learning', 'Die Datei ist unverändert. Alle erneut bestätigen lassen?') }}</p>
						<NcButton type="button" variant="primary" :disabled="busy" :data-test="'notice-reconfirm-' + doc.document_id" @click="publishVersion(doc, 'reconfirm')">
							{{ t('learning', 'Alle erneut bestätigen lassen') }}
						</NcButton>
					</div>
					<NcButton type="submit" variant="primary" :disabled="!versionFile || busy" :data-test="'notice-version-submit-' + doc.document_id">
						{{ t('learning', 'Version veröffentlichen') }}
					</NcButton>
				</form>

				<div v-if="openHistory === doc.document_id" class="notice-docs__history" :data-test="'notice-history-' + doc.document_id">
					<p v-if="historyError" class="notice-docs__error" role="alert">
						{{ historyError }}
					</p>
					<ol v-else class="notice-docs__history-list">
						<li v-for="v in history" :key="v.version_no">
							<strong>{{ t('learning', 'Version {n}', { n: v.version_no }) }}</strong>
							· {{ formatDate(v.published_at) }}
							· {{ v.published_by_name || (v.reason === 'detected' ? t('learning', 'in Dateien geändert') : t('learning', 'unbekannt')) }}
							<template v-if="v.reason === 'reconfirm'">
								· {{ t('learning', 'erneut zu bestätigen') }}
							</template>
							· <span :title="v.content_sha256">{{ shortSha(v.content_sha256) }}</span>
							<p v-if="v.change_note" class="notice-docs__note">
								{{ v.change_note }}
							</p>
						</li>
					</ol>
				</div>
			</li>
		</ul>
	</section>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import { translate as t } from '@nextcloud/l10n'
import { formatLocalDate } from '../utils/relativeTime.js'
import { noticeDuePreview } from '../utils/courseView.js'
import { noticeErrorText } from '../utils/noticeErrors.js'
import { fetchNoticeVersions, publishNoticeVersion, uploadNoticeDocument } from '../services/noticeApi.js'

/**
 * Course type "notice": upload documents and publish new versions of them (instructors).
 *
 * A new version replaces the file's content (same file in the owner's Files, which keeps the old
 * bytes as a file version) and asks everyone assigned to confirm again, with a new deadline. The
 * same bytes once more are refused (409 identical); the form then offers "everyone confirm
 * again" without a new file (reason reconfirm). A document edited in Files meanwhile is not
 * overwritten: the server registers the edit as a version (409 files_edit_registered), the form
 * stays filled and says so, and sending it again replaces the edit. The history is collapsed until asked for.
 */
export default {
	name: 'NoticeDocumentUpload',

	components: { NcButton },

	props: {
		courseId: {
			type: Number,
			required: true,
		},
		// the manager view (NoticeService::managerView)
		notice: {
			type: Object,
			required: true,
		},
	},

	emits: ['changed'],

	data() {
		return {
			uploadFile: null,
			uploadTitle: '',
			busy: false,
			error: '',
			openForm: null,
			versionFile: null,
			versionNote: '',
			identical: false,
			openHistory: null,
			history: [],
			historyError: '',
		}
	},

	computed: {
		documents() {
			return this.notice?.documents || []
		},
		// "n people must confirm again, new deadline …" — only when someone is affected
		reconfirmWarning() {
			const n = Number(this.notice?.active_assignees || 0)
			if (!this.notice?.published_at || n === 0) return ''
			const due = noticeDuePreview(this.notice.deadline_days)
			return t('learning', 'Betroffene Personen: {n}. Sie müssen erneut bestätigen, neue Frist bis {date}.', {
				n,
				date: due ? due.toLocaleDateString() : '',
			})
		},
	},

	methods: {
		t,

		formatDate(seconds) {
			return seconds ? formatLocalDate(seconds) : ''
		},

		shortSha(sha) {
			return typeof sha === 'string' ? sha.slice(0, 12) : ''
		},

		acceptFor(doc) {
			return doc.file_type === 'pdf' ? '.pdf' : '.md'
		},

		// The upload limit (the notice's or PHP's, whichever is lower): checked before sending,
		// so a file PHP would drop is named as too large instead of "no file".
		tooLarge(file) {
			const maxMb = Number(this.notice?.max_upload_mb || 0)
			if (!file || maxMb <= 0 || file.size <= maxMb * 1024 * 1024) return ''
			return noticeErrorText({ response: { data: { error: 'too_large', max_mb: maxMb } } })
		},

		onUploadFile(event) {
			this.uploadFile = event.target.files[0] || null
			this.error = this.tooLarge(this.uploadFile)
		},

		// Another file after a 409: the "unchanged" offer was about the previous one.
		onVersionFile(event) {
			this.versionFile = event.target.files[0] || null
			this.identical = false
			this.error = this.tooLarge(this.versionFile)
		},

		toggleForm(doc) {
			this.openForm = this.openForm === doc.document_id ? null : doc.document_id
			this.versionFile = null
			this.versionNote = ''
			this.identical = false
			this.error = ''
		},

		async toggleHistory(doc) {
			if (this.openHistory === doc.document_id) {
				this.openHistory = null
				return
			}
			this.openHistory = doc.document_id
			this.history = []
			this.historyError = ''
			try {
				this.history = await fetchNoticeVersions(this.courseId, doc.document_id)
			} catch (e) {
				this.historyError = noticeErrorText(e)
			}
		},

		async upload() {
			if (!this.uploadFile) return
			this.error = this.tooLarge(this.uploadFile)
			if (this.error) return
			this.busy = true
			this.error = ''
			try {
				await uploadNoticeDocument(this.courseId, this.uploadFile, this.uploadTitle.trim())
				this.uploadFile = null
				this.uploadTitle = ''
				if (this.$refs.uploadFile) this.$refs.uploadFile.value = ''
				this.$emit('changed')
			} catch (e) {
				this.error = noticeErrorText(e)
			} finally {
				this.busy = false
			}
		},

		async publishVersion(doc, reason) {
			this.error = reason === 'new_file' ? this.tooLarge(this.versionFile) : ''
			if (this.error) return
			this.busy = true
			try {
				await publishNoticeVersion(this.courseId, doc.document_id, {
					file: reason === 'new_file' ? this.versionFile : null,
					note: this.versionNote.trim(),
					reason,
				})
				this.openForm = null
				this.identical = false
				this.versionFile = null
				this.versionNote = ''
				if (this.openHistory === doc.document_id) this.openHistory = null
				this.$emit('changed')
			} catch (e) {
				if (e?.response?.status === 409 && e.response.data?.error === 'identical') {
					this.identical = true
				} else {
					this.identical = false
					this.error = noticeErrorText(e)
					if (e?.response?.data?.error === 'files_edit_registered') {
						// nothing uploaded, but there is a new version (the edit): show it, keep the form
						if (this.openHistory === doc.document_id) this.openHistory = null
						this.$emit('changed')
					}
				}
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.notice-docs {
	display: flex;
	flex-direction: column;
	gap: 12px;
	margin-block-end: 20px;
}

.notice-docs__heading {
	margin: 0;
}

.notice-docs__upload,
.notice-docs__version-form {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 12px;
}

.notice-docs__field {
	display: flex;
	flex-direction: column;
	gap: 4px;
	max-inline-size: 100%;
}

/* the file input is wider than the card on a phone */
.notice-docs__field input {
	max-inline-size: 100%;
}

.notice-docs__label {
	font-weight: 600;
}

.notice-docs__list {
	list-style: none;
	margin: 0;
	padding: 0;
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.notice-docs__item {
	padding: 12px 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.notice-docs__item-head {
	display: flex;
	flex-wrap: wrap;
	gap: 8px 16px;
	align-items: baseline;
}

.notice-docs__title {
	font-weight: 600;
}

.notice-docs__version,
.notice-docs__sha,
.notice-docs__empty,
.notice-docs__note {
	color: var(--color-text-maxcontrast);
	margin: 0;
}

.notice-docs__sha {
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.85em;
}

.notice-docs__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.notice-docs__warning {
	inline-size: 100%;
	margin: 0;
	padding: 8px 12px;
	border-inline-start: 4px solid var(--color-warning);
	background: var(--color-background-hover);
}

.notice-docs__identical {
	inline-size: 100%;
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}

.notice-docs__identical p {
	margin: 0;
}

.notice-docs__error {
	color: var(--color-error-text);
	margin: 0;
}

.notice-docs__history-list {
	margin: 0;
	padding-inline-start: 20px;
}
</style>
