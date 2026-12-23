<template>
	<div class="course-tab-lernraum">
		<!-- A learner whose course offers nothing here got a blank page. The required content decides
			whether there is a materials tab, so this waits for it, and a failed load says so. -->
		<div v-if="nothingOffered" class="lernraum-empty">
			<NcLoadingIcon v-if="!videosLoaded" :size="32" />
			<NcNoteCard v-else-if="videosLoadFailed" type="error" data-test="lernraum-load-failed">
				<p>{{ t('learning', 'Der Lernraum konnte nicht vollständig geladen werden.') }}</p>
				<NcButton variant="secondary" @click="fetchCourseVideos">
					{{ t('learning', 'Erneut versuchen') }}
				</NcButton>
			</NcNoteCard>
			<div v-else data-test="lernraum-nothing-offered">
				<NcEmptyContent :name="t('learning', 'Noch keine Lernangebote')">
					<template #description>
						{{ t('learning', 'Deine Kursleitung hat in diesem Kurs noch keine Lernangebote freigegeben. Schau später noch einmal vorbei.') }}
					</template>
				</NcEmptyContent>
			</div>
		</div>

		<div v-if="visibleSubTabs.length > (isNotice ? 1 : 0)" class="lernraum-subnav" role="tablist" @keydown="moveTablistFocus" :aria-label="t('learning', 'Lernraum Bereiche')">
			<button
				v-for="tab in visibleSubTabs"
				:key="tab.id"
				type="button"
				class="lernraum-pill"
				:class="{ active: currentSubTab === tab.id }"
				role="tab"
				:aria-selected="currentSubTab === tab.id ? 'true' : 'false'"
				@click="selectSubTab(tab.id)">
				{{ tab.label }}
			</button>
		</div>

		<div v-if="isInstructor && currentSubTab === 'pools'" class="pools-section">
			<div class="section-header">
				<h4>{{ t('learning', 'Course Pools') }}</h4>
				<NcButton class="add-pool-btn" @click="openAddPoolModal">
					{{ t('learning', '+ Add Pool') }}
				</NcButton>
			</div>

			<NcNoteCard type="info" class="course-pool-help">
				{{ t('learning', 'Students practice exactly the pools assigned here. Optional filters can limit a pool to one exam key, one chapter or explicit question IDs without changing the original pool. "Required + enforced" blocks optional pools until every filtered question in the required pool was answered at least once.') }}
			</NcNoteCard>

			<div v-if="coursePools.length > 0" class="pool-list">
				<div
					v-for="pool in sortedPools"
					:key="pool.pool_id"
					class="pool-item"
					@click="$emit('openPool', pool.pool_id)">
					<span class="pool-sort-order">{{ (pool.sort_order || 0) + 1 }}.</span>
					<div class="pool-info">
						<!-- GitHub #64: the pool name opens the pool; the row holds the Rules and remove buttons, so it is no button itself. -->
						<button type="button" class="pool-name pool-item-open" @click.stop="$emit('openPool', pool.pool_id)">{{ pool.pool_name }}</button>
						<div class="pool-meta-row">
							<span class="pool-questions">
								{{ questionCountLabel(pool.question_count || 0) }}
							</span>
							<span v-if="poolLanguageSummary(pool)" class="pool-language-summary">
								{{ poolLanguageSummary(pool) }}
							</span>
						</div>
					</div>
					<div class="pool-badges">
						<span v-if="pool.exam_relevant" class="required-badge exam-relevant-badge">
							{{ t('learning', 'Exam') }}
						</span>
						<span v-if="pool.required" class="required-badge">
							{{ t('learning', 'Required') }}
						</span>
						<span v-if="pool.required_enforced" class="required-badge required-enforced-badge">
							{{ t('learning', 'Enforced') }}
						</span>
						<span v-for="summary in poolRuleSummary(pool)" :key="pool.pool_id + '-' + summary" class="filter-badge">
							{{ summary }}
						</span>
					</div>
					<NcButton
						variant="tertiary"
						size="small"
						class="pool-rules-btn"
						@click.stop="openPoolRulesModal(pool)">
						{{ t('learning', 'Rules') }}
					</NcButton>
					<NcButton
						variant="tertiary"
						size="small"
						class="remove-pool-btn"
						:aria-label="t('learning', 'Remove pool')"
						@click.stop="confirmRemovePool(pool)">
						{{ t('learning', 'Remove') }}
					</NcButton>
				</div>
			</div>

			<NcEmptyContent
				v-else
				:name="t('learning', 'No pools assigned')">
				<template #description>
					{{ t('learning', 'Add question pools to this course') }}
				</template>
				<!-- GitHub #92: the one thing to do on an empty course, right where the eye is; the
					same dialog as the button at the top. -->
				<template #action>
					<NcButton variant="primary" class="empty-add-pool-btn" @click="openAddPoolModal">
						{{ t('learning', 'Pools hinzufügen') }}
					</NcButton>
				</template>
			</NcEmptyContent>

			<div v-if="courseToolTabs.length" class="course-tools-callout">
				<div class="course-tools-callout__header">
					<h5>{{ t('learning', 'Simulatoren im Kurs') }}</h5>
					<p>{{ t('learning', 'Diese Werkzeuge sind für diesen Kurs freigeschaltet und lassen sich direkt im Werkzeuge-Bereich öffnen.') }}</p>
				</div>
				<div class="course-tools-grid">
					<button
						v-for="tool in courseToolTabs"
						:key="'instructor-tool-' + tool.id"
						type="button"
						class="course-tool-chip"
						@click="openCourseTool(tool.id)"
					>
						<span class="course-tool-chip__icon" aria-hidden="true">{{ tool.icon }}</span>
						<span>{{ tool.shortLabel }}</span>
					</button>
				</div>
			</div>
		</div>

		<div v-else-if="currentSubTab === 'practice' && !isInstructor" class="student-learning-section practice-exam-section">
			<ExamMode
				practice
				:courseId="courseId"
				:practiceConfig="practiceConfig"
				:totalQuestions="practiceConfig.questions"
				:contentLanguage="contentLanguage"
				:gamification-enabled="gamificationEnabled"
				@back="selectSubTab(defaultSubTab())" />
		</div>

		<div v-else-if="isStudentLearningTab" class="student-learning-section">
			<div v-if="!selectedLearningPool" class="pools-section">
				<div class="section-header">
					<h4>{{ activeLearningModeLabel }}</h4>
				</div>

				<!-- GitHub #39: a certified course's Exam tab shows the certificate state from /pass-status. -->
				<div v-if="examCertStatus" class="exam-cert-summary">
					<span class="exam-cert-summary__threshold">{{ t('learning', 'Bestehensgrenze: {percent} %', { percent: examCertStatus.threshold }) }}</span>
					<span v-if="!examCertRequiresPools" class="exam-cert-status">
						<CertPoolResult :best-score="examCertStatus.score ?? null" :passed="examCertStatus.passed === true" />
					</span>
				</div>

				<!-- GitHub #92: the exam tab also leads on — to the certificate once there is one, to
					the instructors when a pool has no attempt left. -->
				<div v-if="examCertReady && examGuide && examGuide.certificate" class="exam-next-step" data-test="exam-tab-certificate">
					<NcButton variant="primary" data-test="exam-tab-certificate-button" @click="guideTo('summary')">
						{{ t('learning', 'Zu meinem Zertifikat') }}
					</NcButton>
				</div>
				<NcNoteCard v-else-if="examExhaustedPools.length > 0" type="warning" class="exam-next-step" data-test="exam-tab-exhausted">
					<p>{{ t('learning', 'Keine Prüfungsversuche mehr für: {pools}. Deine Kursleitung wurde benachrichtigt und kann einen neuen Zertifizierungszyklus öffnen.', { pools: examExhaustedPools.join(', ') }, undefined, RAW) }}</p>
					<NcButton v-if="examGuide && examGuide.askInstructor" variant="primary" data-test="exam-tab-ask" @click="guideTo('my-questions')">
						{{ t('learning', 'Frage an die Kursleitung') }}
					</NcButton>
				</NcNoteCard>

				<div v-if="coursePools.length > 0" class="pool-list">
					<div
						v-for="pool in sortedPools"
						:key="'learning-' + pool.pool_id"
						class="pool-item"
						:class="{ 'pool-item-loading': loadingLearningPoolId === pool.pool_id, 'pool-item-locked': pool.locked_for_student, 'pool-item--cert': !!examCertPool(pool) }"
						tabindex="0"
						role="button"
						@click="selectLearningPool(pool)"
						@keydown.enter="selectLearningPool(pool)"
						@keydown.space.prevent="selectLearningPool(pool)">
						<div class="pool-info">
							<span class="pool-name">{{ pool.pool_name }}</span>
							<div class="pool-meta-row">
								<span class="pool-questions">
									{{ questionCountLabel(getLearningPoolQuestionCount(pool)) }}
								</span>
								<span v-if="poolLanguageSummary(pool)" class="pool-language-summary">
									{{ poolLanguageSummary(pool) }}
								</span>
							</div>
							<!-- GitHub #92: the wait after a failed attempt, also when the learner comes back later -->
							<span v-if="examPoolWaitSeconds(pool) > 0" class="pool-exam-wait" data-test="exam-pool-wait">
								<span aria-hidden="true">{{ examPoolWaitText(pool) }}</span>
								<span class="hidden-visually">{{ examPoolNextStartText(pool) }}</span>
							</span>
						</div>
						<div class="pool-badges">
							<!-- GitHub #39: the learning-path "Required" says nothing about the certificate; a certified course's Exam tab shows the certificate state instead. -->
							<span v-if="pool.required && !showExamCertStatus" class="required-badge">
								{{ t('learning', 'Required') }}
							</span>
							<span v-if="pool.required_enforced" class="required-badge required-enforced-badge">
								{{ t('learning', 'Enforced') }}
							</span>
							<span
								v-for="summary in poolRuleSummary(pool)"
								:key="'student-' + pool.pool_id + '-' + summary"
								class="filter-badge">
								{{ summary }}
							</span>
						</div>
						<span v-if="examCertPool(pool)" class="exam-cert-status">
							<CertPoolResult :best-score="examCertPool(pool).best_score ?? null" :passed="examCertPool(pool).passed === true" />
						</span>
					</div>
				</div>

				<NcNoteCard v-if="currentRequiredBlockers.length > 0" type="warning" class="required-lock-note">
					{{ t('learning', 'Optional pools are locked until these required pools are completed once: {names}', { names: currentRequiredBlockers.join(', ') }, undefined, RAW) }}
				</NcNoteCard>

				<!-- GitHub #39: its own condition — as v-else it hung on the blocker warning above and showed under every filled list. -->
				<NcEmptyContent
					v-if="coursePools.length === 0"
					:name="t('learning', 'No pools assigned')">
					<template #description>
						{{ t('learning', 'No question pools are available in this course yet.') }}
					</template>
				</NcEmptyContent>
			</div>

			<TrainingMode
				v-else-if="currentSubTab === 'training'"
				:poolId="selectedLearningPool.pool_id"
				:courseId="courseId"
				:totalQuestions="selectedLearningPoolQuestionCount"
				:contentLanguage="contentLanguage"
				:hasSimulatorQuestions="(selectedLearningPool.pbq_count || 0) > 0"
				@back="resetLearningPoolSelection" />

			<LeitnerMode
				v-else-if="currentSubTab === 'leitner'"
				:poolId="selectedLearningPool.pool_id"
				:courseId="courseId"
				:contentLanguage="contentLanguage"
				:fsrsDetailedStats="fsrsDetailedStats"
				@back="resetLearningPoolSelection" />

			<ExamMode
				v-else-if="currentSubTab === 'exam'"
				:poolId="selectedLearningPool.pool_id"
				:courseId="courseId"
				:totalQuestions="selectedLearningPoolExamQuestionCount"
				:contentLanguage="contentLanguage"
				:courseCertification="examCertification"
				:next-start-at="examPoolNextStart(selectedLearningPool)"
				:server-clock-offset="examClockOffset"
				:poolPractice="poolPracticeConfig"
				:examScope="selectedLearningPool.exam_scope || null"
				:pool-name="selectedLearningPool.pool_name || ''"
				:gamification-enabled="gamificationEnabled"
				:guide="examGuide"
				@guide="guideTo"
				@open-pool="openNextExam"
				@back="onExamBack" />

			<!-- below the pools: what the course asks for comes first -->
			<div v-if="!selectedLearningPool && courseToolTabs.length" class="course-tools-callout">
				<div class="course-tools-callout__header">
					<h5>{{ t('learning', 'Simulatoren im Kurs') }}</h5>
					<p>{{ t('learning', 'Diese Werkzeuge sind für deinen Kurs freigeschaltet und öffnen direkt den passenden Simulator.') }}</p>
				</div>
				<div class="course-tools-grid">
					<button
						v-for="tool in courseToolTabs"
						:key="'student-tool-' + tool.id"
						type="button"
						class="course-tool-chip"
						@click="openCourseTool(tool.id)"
					>
						<span class="course-tool-chip__icon" aria-hidden="true">{{ tool.icon }}</span>
						<span>{{ tool.shortLabel }}</span>
					</button>
				</div>
			</div>
		</div>

		<div v-else-if="currentSubTab === 'tools'" class="course-tools-section">
			<div class="section-header course-tools-section__header">
				<div>
					<h4>{{ t('learning', 'Werkzeuge') }}</h4>
					<p>{{ t('learning', 'Alle freigeschalteten Simulatoren dieses Kurses bleiben direkt im Lernraum verfügbar.') }}</p>
				</div>
			</div>

			<NcEmptyContent
				v-if="courseToolTabs.length === 0"
				:name="t('learning', 'Keine Werkzeuge freigeschaltet')">
				<template #description>
					{{ t('learning', 'Aktiviere Werkzeuge in der Kursverwaltung, damit sie hier erscheinen.') }}
				</template>
			</NcEmptyContent>

			<template v-else>
				<div class="sim-nav" role="tablist" :aria-label="t('learning', 'Werkzeuge im Kurs')" @keydown="moveTablistFocus">
					<button
						v-for="tool in courseToolTabs"
						:key="'course-tool-tab-' + tool.id"
						type="button"
						class="sim-nav__item"
						:class="{ 'sim-nav__item--active': activeToolId === tool.id }"
						role="tab"
						:aria-selected="activeToolId === tool.id ? 'true' : 'false'"
						@click="selectTool(tool.id)">
						<span class="sim-nav__icon" aria-hidden="true">{{ tool.icon }}</span>
						<span class="sim-nav__label">{{ tool.shortLabel }}</span>
					</button>
				</div>

				<div class="course-tool-runtime">
					<SubnetCalculator v-if="activeToolId === 'subnet'" />
					<DnsResolver v-else-if="activeToolId === 'dns'" />
					<FirewallBuilder v-else-if="activeToolId === 'firewall'" />
					<PortScanner v-else-if="activeToolId === 'portscan'" />
					<RoutingTable v-else-if="activeToolId === 'routing'" />
					<NatTable v-else-if="activeToolId === 'nat'" />
					<WiresharkLite v-else-if="activeToolId === 'wireshark'" />
					<AuthFlowSimulator v-else-if="activeToolId === 'authflow'" />
				</div>
			</template>
		</div>

		<div v-else-if="currentSubTab === 'curriculum' && isInstructor" class="curriculum-section">
			<div class="curriculum-header">
				<h3>{{ t('learning', 'Themensteuerung') }}</h3>
				<p class="curriculum-desc" data-test="curriculum-desc">{{ t('learning', 'Lege fest, welche Kapitel aktuell im Kurs aktiv sind. Bei aktivem Filter kommen in Training, Leitner, Prüfung, Probeprüfung, Duell und Gameshow dieses Kurses nur Fragen aus den gewählten Kapiteln vor, auch in der Prüfung für das Zertifikat. Fragen ohne Kapitel-Schlüssel fallen dann heraus. Ist kein Kapitel gewählt, wirkt der Filter nicht.') }}</p>
				<p class="curriculum-desc">{{ t('learning', 'Die Kapitel stammen aus dem Kapitel-Schlüssel der einzelnen Fragen, nicht aus den Pool-Einstellungen.') }}</p>
			</div>

			<div v-if="loadingCurriculum" class="curriculum-loading">
				<NcLoadingIcon :size="32" />
			</div>
			<template v-else>
				<div class="curriculum-toggle">
					<NcCheckboxRadioSwitch
						:model-value="curriculumEnabled"
						@update:model-value="curriculumEnabled = $event">
						{{ t('learning', 'Kapitel-Filter aktiv') }}
					</NcCheckboxRadioSwitch>
				</div>

				<div v-if="curriculumEnabled" class="curriculum-chapters">
					<div v-if="curriculumAvailableChapters.length === 0" class="curriculum-empty">
						{{ t('learning', 'Keine Kapitelmetadaten gefunden. Importiere Fragen mit chapter_key-Werten, um diesen Filter zu nutzen.') }}
					</div>
					<template v-else>
						<div class="curriculum-select-actions">
							<NcButton size="small" @click="selectAllChapters">{{ t('learning', 'Alle') }}</NcButton>
							<NcButton size="small" @click="selectedChapterKeys = []">{{ t('learning', 'Keine') }}</NcButton>
						</div>
						<div
							v-for="chapter in curriculumAvailableChapters"
							:key="chapter.chapter_key"
							class="curriculum-chapter-row">
							<NcCheckboxRadioSwitch
								:model-value="selectedChapterKeys.includes(chapter.chapter_key)"
								@update:model-value="toggleChapter(chapter.chapter_key, $event)">
								<span class="chapter-title">{{ chapter.chapter_title || chapter.chapter_key }}</span>
								<span v-if="chapter.chapter_order" class="chapter-order">{{ t('learning', 'Kap. {n}', { n: chapter.chapter_order }) }}</span>
							</NcCheckboxRadioSwitch>
						</div>
					</template>
				</div>

				<div class="curriculum-actions">
					<NcButton variant="primary" :disabled="savingCurriculum" @click="saveCurriculumScope">
						{{ savingCurriculum ? t('learning', 'Saving...') : t('learning', 'Save') }}
					</NcButton>
					<span v-if="curriculumSaved" class="curriculum-saved-hint">✓ {{ t('learning', 'Saved.') }}</span>
				</div>
			</template>
		</div>

		<!-- GitHub #75: one tab for the material. Instructors tick "Required" in the file list and
			set the switches and videos below it; learners get the required content (to confirm or
			watch) first, the optional files below it, the privacy notice last. -->
		<div v-else-if="currentSubTab === 'materials' && isInstructor" class="tab-content materials-section">
			<!-- Course type "notice": text, deadline and publishing on top, then the documents with
				upload and versions. The folder, scan and required-content switches do not exist here. -->
			<template v-if="isNotice">
				<p v-if="noticeLoadError" class="notice-load-error" role="alert" data-test="notice-load-error">
					{{ t('learning', 'Der Aushang konnte nicht geladen werden.') }}
					<NcButton variant="tertiary" @click="loadNoticeView">
						{{ t('learning', 'Erneut versuchen') }}
					</NcButton>
				</p>
				<NoticeHeader
					v-if="noticeView"
					:course-id="courseId"
					:notice="noticeView"
					editable
					@updated="noticeView = $event" />
				<NoticeDocumentUpload
					v-if="noticeView"
					:course-id="courseId"
					:notice="noticeView"
					@changed="onNoticeDocumentsChanged" />
			</template>
			<CourseMaterials
				:key="'materials-' + noticeMaterialsKey"
				:course-id="courseId"
				:is-instructor="isInstructor"
				:ai-enabled="aiEnabled"
				:notice="isNotice"
				:exam-gate-off="course?.video_gate_enabled !== true"
				@required-changed="requiredReloadKey++"
				@error="$emit('error', $event)" />
			<RequiredContentSettings
				v-if="!isNotice"
				class="materials-required-settings"
				:course-id="courseId"
				:course="course"
				:reload-key="requiredReloadKey"
				@course-patched="$emit('course-patched', $event)"
				@error="$emit('error', $event)" />
		</div>

		<div v-else-if="currentSubTab === 'materials'" class="tab-content materials-section student-videos-section">
			<!-- Course type "notice": the text and the next due date above the documents -->
			<NoticeHeader v-if="isNotice && noticeMe" :course-id="courseId" :notice="noticeMe" />
			<template v-if="normalizedCourseVideos.length > 0">
				<!-- GitHub #35 (B4): the lock is named only when the course switched it on, and it
					locks the exam only. -->
				<NcNoteCard v-if="examGated && !allVideoGatesComplete" type="warning" class="video-gate-note" data-test="required-content-locked">
					{{ examLockNote }}
				</NcNoteCard>
				<NcNoteCard v-else-if="examGated" type="success" class="video-gate-note" data-test="required-content-unlocked">
					{{ t('learning', 'Alle Pflichtinhalte abgeschlossen. Die Prüfung ist freigeschaltet.') }}
				</NcNoteCard>
				<NcNoteCard v-else-if="allVideoGatesComplete" type="success" class="video-gate-note">
					{{ t('learning', 'Alle Pflichtinhalte abgeschlossen.') }}
				</NcNoteCard>

				<h4 class="materials-heading">
					{{ t('learning', 'Pflichtinhalte') }}
				</h4>
				<!-- Fresh-eyes C5: with many documents the learner sees how many are left -->
				<p class="materials-progress" data-test="required-content-progress">
					{{ t('learning', 'Abgeschlossen: {done} von {total}', requiredContentProgress) }}
				</p>
				<!-- Fresh-eyes C5: an instructor previewing the course is no learner of it; the server
					refuses his confirmation (VideoProgressController), the page says so first. -->
				<NcNoteCard v-if="previewsAsStudent" type="info" class="video-gate-note" data-test="required-content-preview">
					{{ t('learning', 'Schüler-Ansicht: Hier bestätigen Lernende ihre Pflichtdokumente. Du bist in diesem Kurs Lehrkraft, deshalb wird nichts für dich gespeichert.') }}
				</NcNoteCard>
				<ul class="video-item-list" data-test="required-content-learner">
					<li v-for="item in normalizedCourseVideos" :key="'video-' + item.id" class="video-item">
						<div class="video-item__header">
							<span class="video-item__title">{{ item.title || defaultVideoTitle(item) }}</span>
							<span
								class="video-item__status"
								:class="isItemComplete(item.id) ? 'video-item__status--done' : 'video-item__status--pending'">
								{{ isItemComplete(item.id) ? t('learning', '✓ Abgeschlossen') : t('learning', 'Noch nicht abgeschlossen') }}
							</span>
						</div>

						<VideoPlayer
							v-if="item.sourceType === 'nc-files'"
							:content-id="item.id"
							:duration-seconds="item.durationSeconds"
							:subtitle-ref="item.subtitleRef"
							:title="item.title"
							:initial-completed="isItemComplete(item.id)"
							@completed="onItemCompleted"
							@progress="onItemProgress" />

						<VideoConsentOverlay
							v-else-if="item.sourceType === 'vimeo' || item.sourceType === 'youtube-nocookie'"
							:source-type="item.sourceType"
							:embed-id="item.ref"
							:title="item.title"
							:content-id="item.id"
							:duration-seconds="item.durationSeconds"
							:initial-completed="isItemComplete(item.id)"
							@completed="onItemCompleted"
							@progress="onItemProgress" />

						<template v-else-if="item.sourceType === 'document'">
							<!-- Course type "notice": state, version, what changed and the due date -->
							<div
								v-if="isNotice && noticeDocuments[item.id]"
								class="video-item__notice-meta"
								:data-test="'notice-document-' + item.id">
								<span
									class="notice-status-chip"
									:class="'notice-status-chip--' + noticeDocuments[item.id].status"
									:data-test="'notice-document-status-' + item.id">{{ noticeStatusLabel(noticeDocuments[item.id].status) }}</span>
								<span>{{ noticeVersionLine(noticeDocuments[item.id]) }}</span>
								<span v-if="noticeDueLine(noticeDocuments[item.id])" :data-test="'notice-document-due-' + item.id">{{ noticeDueLine(noticeDocuments[item.id]) }}</span>
							</div>
							<p
								v-if="isNotice && noticeDocuments[item.id] && noticeDocuments[item.id].change_note"
								class="video-item__notice"
								:data-test="'notice-document-note-' + item.id">
								{{ t('learning', 'Was ist neu: {note}', { note: noticeDocuments[item.id].change_note }) }}
							</p>
							<!-- GitHub #75: why a confirmed document is open again -->
							<p
								v-if="documentState(item) === 'updated'"
								class="video-item__notice"
								:data-test="'document-updated-' + item.id">
								{{ t('learning', 'Seit deiner Bestätigung aktualisiert. Bitte lies es noch einmal und bestätige erneut.') }}
							</p>
							<p
								v-else-if="documentState(item) === 'again'"
								class="video-item__notice"
								:data-test="'document-again-' + item.id">
								{{ t('learning', 'Für den aktuellen Zertifizierungszeitraum noch nicht bestätigt.') }}
							</p>
							<div class="video-item__document">
								<!-- GitHub #86: the server records the open; the state is read again afterwards -->
								<a
									v-if="documentUrl(item)"
									:href="documentUrl(item)"
									target="_blank"
									rel="noopener noreferrer"
									class="video-item__doc-link"
									:data-test="'document-open-' + item.id"
									@click="onDocumentLinkClick($event, item)"
									@auxclick="onDocumentOpened(item)">
									{{ t('learning', 'Dokument öffnen') }}
								</a>
								<NcButton
									variant="primary"
									:data-test="'document-confirm-' + item.id"
									:disabled="previewsAsStudent || isItemComplete(item.id) || documentPending[item.id] || !documentUrl(item) || needsOpen(item)"
									:aria-describedby="confirmDescribedBy(item)"
									@click="markDocumentRead(item)">
									{{ isItemComplete(item.id)
										? t('learning', 'Als gelesen bestätigt')
										: (documentPending[item.id] ? t('learning', 'Wird gespeichert…') : t('learning', 'Lesen bestätigen')) }}
								</NcButton>
							</div>
							<!-- GitHub #86: the course asks for an open of this version first -->
							<p
								v-if="documentUrl(item) && needsOpen(item) && !previewsAsStudent"
								:id="'document-open-first-' + item.id"
								class="video-item__hint"
								:data-test="'document-open-first-' + item.id">
								{{ t('learning', 'Öffne das Dokument zuerst. Danach kannst du es als gelesen bestätigen.') }}
							</p>
							<!-- GitHub #75 (review): no link to open it, nothing to confirm -->
							<p
								v-if="!documentUrl(item) && !isItemComplete(item.id)"
								:id="'document-unavailable-' + item.id"
								class="video-item__notice"
								:data-test="'document-unavailable-' + item.id">
								{{ t('learning', 'Das Dokument kann gerade nicht geöffnet werden. Bestätigen geht erst wieder, wenn es verfügbar ist. Wende dich bitte an deine Lehrkraft.') }}
							</p>
						</template>
					</li>
				</ul>

				<!-- GitHub #92: all required content done — one button leads on to the next step -->
				<div v-if="allVideoGatesComplete && materialsNext" class="materials-next-step" data-test="materials-next-step">
					<NcButton variant="primary" data-test="materials-next-step-button" @click="guideTo(materialsNext)">
						{{ materialsNextLabel }}
					</NcButton>
				</div>

				<!-- GitHub #90 (U2): learners get has_material_folder, not the folder path -->
				<template v-if="!isNotice && course && (course.material_folder || course.has_material_folder)">
					<h4 class="materials-heading">
						{{ t('learning', 'Weiteres Lernmaterial') }}
					</h4>
					<p class="materials-optional-note">
						{{ t('learning', 'Diese Dateien sind freiwillig. Eine Bestätigung ist nicht nötig.') }}
					</p>
					<CourseMaterials
						:course-id="courseId"
						:is-instructor="false"
						:ai-enabled="aiEnabled"
						:exclude-document-ids="requiredDocumentIdsForLearner"
						:optional-hint="true"
						:hide-empty="true" />
				</template>

				<TrainingPrivacyNotice collapsible class="materials-privacy" :document-opens="course?.open_before_confirm === true" :notice="isNotice" />
			</template>
			<CourseMaterials
				v-else
				:course-id="courseId"
				:is-instructor="false"
				:ai-enabled="aiEnabled" />
		</div>

		<div v-else-if="currentSubTab === 'knowledge' && isInstructor && aiEnabled" class="tab-content knowledge-section">
			<CourseKnowledgeImport :course-id="courseId" :is-instructor="isInstructor" />
			<KnowledgeModeration :course-id="courseId" @pending-count="handleKnowledgePendingCount" />
		</div>

		<NcModal
			v-if="showAddPoolModal"
			:show="showAddPoolModal"
			@update:show="onAddPoolModalShowChanged"
			@close="closeAddPoolModal"
			@closing="closeAddPoolModal">
			<div class="modal-content">
				<h3>{{ t('learning', 'Add Pool to Course') }}</h3>

				<div v-if="poolsLoading" class="loading-container">
					<NcLoadingIcon :size="44" />
					<p>{{ t('learning', 'Loading available pools...') }}</p>
				</div>

				<template v-else>
					<NcNoteCard v-if="poolModalError" type="error" class="modal-error">
						{{ poolModalError }}
					</NcNoteCard>

					<div v-if="availablePools.length > 0" class="pool-select-list">
						<!-- GitHub #97: a pool shared "View only" cannot be added (the server lets only the
							owner and edit shares do it); it stays in the list, greyed out with the reason,
							so the instructor sees why instead of a failed request. -->
						<div
							v-for="pool in availablePools"
							:key="pool.id"
							class="pool-select-item"
							:class="{ disabled: isPoolAlreadyAdded(pool.id), 'view-only': !isPoolAlreadyAdded(pool.id) && isPoolViewOnly(pool), selected: selectedPoolIds.includes(pool.id) }"
							tabindex="0"
							role="checkbox"
							:aria-checked="selectedPoolIds.includes(pool.id) ? 'true' : 'false'"
							:aria-disabled="isPoolAlreadyAdded(pool.id) || isPoolViewOnly(pool) ? 'true' : undefined"
							:aria-describedby="!isPoolAlreadyAdded(pool.id) && isPoolViewOnly(pool) ? 'pool-view-only-' + pool.id : undefined"
							@click="togglePoolSelection(pool)"
							@keydown.enter="togglePoolSelection(pool)"
							@keydown.space.prevent="togglePoolSelection(pool)">
							<div class="pool-select-info">
								<span class="pool-select-name">{{ pool.name }}</span>
								<span v-if="pool.description" class="pool-select-desc">{{ pool.description }}</span>
								<span
									v-if="!isPoolAlreadyAdded(pool.id) && isPoolViewOnly(pool)"
									:id="'pool-view-only-' + pool.id"
									class="pool-view-only-reason">
									{{ t('learning', 'Nur Besitzer oder Bearbeitende können diesen Pool einem Kurs hinzufügen.') }}
								</span>
							</div>
							<span v-if="isPoolAlreadyAdded(pool.id)" class="pool-already-added">
								{{ t('learning', 'Already added') }}
							</span>
							<span v-else-if="isPoolViewOnly(pool)" class="pool-view-only-badge">
								{{ t('learning', 'View only') }}
							</span>
							<span v-else-if="selectedPoolIds.includes(pool.id)" class="pool-check">✓</span>
						</div>
						<div v-if="selectedPoolIds.length > 0" class="pool-add-confirm">
							<NcButton variant="primary" :disabled="savingPool" @click="addSelectedPools">
								{{ savingPool
									? t('learning', 'Adding...')
									: t('learning', 'Add {n} pool(s)', { n: selectedPoolIds.length }) }}
							</NcButton>
						</div>
					</div>

					<NcEmptyContent
						v-else
						:name="t('learning', 'No pools available')">
						<template #description>
							{{ t('learning', 'Create question pools first before adding them to a course.') }}
						</template>
					</NcEmptyContent>
				</template>
			</div>
		</NcModal>

		<NcModal v-if="showRemovePoolModal" @close="showRemovePoolModal = false" @closing="showRemovePoolModal = false" size="small">
			<div class="modal-content">
				<h3>{{ t('learning', 'Remove Pool') }}</h3>
				<p>{{ t('learning', 'Remove "{name}" from this course? Students will lose access to these questions.', { name: removingPool ? removingPool.pool_name : '' }) }}</p>
				<div class="modal-actions">
					<NcButton variant="tertiary" :disabled="savingPool" @click="showRemovePoolModal = false">
						{{ t('learning', 'Cancel') }}
					</NcButton>
					<NcButton variant="error" :disabled="savingPool" @click="removePool">
						{{ savingPool ? t('learning', 'Removing...') : t('learning', 'Remove') }}
					</NcButton>
				</div>
			</div>
		</NcModal>

		<NcModal v-if="showPoolRulesModal" @close="closePoolRulesModal" @closing="closePoolRulesModal" size="normal">
			<div class="modal-content">
				<h3>{{ t('learning', 'Pool Rules') }}</h3>
				<p v-if="editingPoolRules" class="rules-pool-name">{{ editingPoolRules.pool_name }}</p>

				<NcNoteCard v-if="poolRulesError" type="error" class="modal-error">
					{{ poolRulesError }}
				</NcNoteCard>

				<div class="rules-field">
					<label class="rules-checkbox">
						<input v-model="poolRulesForm.examRelevant" type="checkbox">
						<span>{{ t('learning', 'Exam relevant (counts towards exam readiness)') }}</span>
					</label>
				</div>

				<div class="rules-field">
					<label class="rules-checkbox">
						<input v-model="poolRulesForm.required" type="checkbox">
						<span>{{ t('learning', 'Show this pool as required') }}</span>
					</label>
				</div>

				<div class="rules-field">
					<label class="rules-checkbox">
						<input v-model="poolRulesForm.requiredEnforced" type="checkbox" :disabled="!poolRulesForm.required">
						<span>{{ t('learning', 'Block optional pools until every filtered question here was answered once') }}</span>
					</label>
				</div>

				<!-- GitHub #35: these switches look like certificate settings but are not. -->
				<p class="rules-help rules-cert-hint" data-test="pool-rules-cert-hint">
					{{ t('learning', 'Only the "Required pools" selection under Administration → Course rules → Certification decides about the certificate. These switches do not change that.') }}
				</p>

				<!-- GitHub #47: the scope of a counting exam on this pool, in this course only. -->
				<fieldset class="rules-field rules-exam-scope" data-test="pool-rules-exam-scope">
					<legend>{{ t('learning', 'Prüfung in diesem Kurs') }}</legend>
					<div class="rules-exam-scope__inputs">
						<div class="rules-exam-scope__input">
							<label for="pool-rule-exam-questions">{{ t('learning', 'Fragen pro Prüfung') }}</label>
							<input
								id="pool-rule-exam-questions"
								v-model="poolRulesForm.examQuestions"
								type="number"
								min="1"
								:max="poolRulesMaxQuestions || null"
								step="1"
								inputmode="numeric"
								class="nc-input"
								data-test="pool-rule-exam-questions"
								:placeholder="examQuestionsPlaceholder">
						</div>
						<div class="rules-exam-scope__input">
							<label for="pool-rule-exam-minutes">{{ t('learning', 'Zeitlimit (Minuten)') }}</label>
							<input
								id="pool-rule-exam-minutes"
								v-model="poolRulesForm.examMinutes"
								type="number"
								min="1"
								max="600"
								step="1"
								inputmode="numeric"
								class="nc-input"
								data-test="pool-rule-exam-minutes"
								:placeholder="examMinutesPlaceholder">
						</div>
					</div>
					<p class="rules-help">
						{{ t('learning', 'Gilt nur für Prüfungen in diesem Kurs. Die Fragen werden bei jedem Versuch zufällig aus dem Pool gezogen. Leere Felder übernehmen die Kurs-Vorgabe aus Verwaltung → Kursregeln → Zertifizierung; ohne Vorgabe richtet sich die Prüfung wie bisher nach der Poolgröße.') }}
					</p>
				</fieldset>

				<div class="rules-field">
					<label for="pool-rule-exam">{{ t('learning', 'Exam key filter') }}</label>
					<select id="pool-rule-exam" v-model="poolRulesForm.filterExamKey" class="nc-input">
						<option value="">{{ t('learning', 'No exam filter') }}</option>
						<option v-for="examKey in currentPoolExamOptions" :key="examKey" :value="examKey">
							{{ examKey }}
						</option>
					</select>
				</div>

				<div class="rules-field">
					<label for="pool-rule-chapter">{{ t('learning', 'Chapter filter') }}</label>
					<select id="pool-rule-chapter" v-model="poolRulesForm.filterChapterKey" class="nc-input">
						<option value="">{{ t('learning', 'No chapter filter') }}</option>
						<option v-for="chapter in currentPoolChapterOptions" :key="chapter.key" :value="chapter.key">
							{{ chapter.order ? chapter.order + ' - ' + chapter.title : chapter.title }}
						</option>
					</select>
				</div>

				<div class="rules-field">
					<label for="pool-rule-question-ids">{{ t('learning', 'Specific question IDs') }}</label>
					<textarea
						id="pool-rule-question-ids"
						v-model="poolRulesForm.filterQuestionIdsText"
						rows="3"
						class="nc-input"
						:placeholder="t('learning', 'Optional comma-separated question IDs, e.g. 101, 102, 205')"></textarea>
					<p class="rules-help">
						{{ t('learning', 'Leave empty to use the full pool or the selected exam/chapter subset.') }}
					</p>
				</div>

				<div class="modal-actions">
					<NcButton variant="tertiary" :disabled="savingPoolRules" @click="closePoolRulesModal">
						{{ t('learning', 'Cancel') }}
					</NcButton>
					<NcButton variant="primary" :disabled="savingPoolRules" @click="savePoolRules">
						{{ savingPoolRules ? t('learning', 'Saving...') : t('learning', 'Save Rules') }}
					</NcButton>
				</div>
			</div>
		</NcModal>
		<!-- GitHub #110: a required Markdown document is read inside Learning -->
		<MaterialReader
			v-if="readerItem && documentUrl(readerItem)"
			:url="documentUrl(readerItem)"
			:file-name="readerItem.title || defaultVideoTitle(readerItem)"
			@loaded="onReaderLoaded(readerItem)"
			@close="onReaderClosed" />
	</div>
</template>

<script>
import { defineAsyncComponent } from 'vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcModal from '@nextcloud/vue/components/NcModal'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import AuthFlowSimulator from './AuthFlowSimulator.vue'
import CertPoolResult from './CertPoolResult.vue'
import CourseKnowledgeImport from './CourseKnowledgeImport.vue'
import CourseMaterials from './CourseMaterials.vue'
import NoticeDocumentUpload from './NoticeDocumentUpload.vue'
import NoticeHeader from './NoticeHeader.vue'
import DnsResolver from './DnsResolver.vue'
import ExamMode from './ExamMode.vue'
import FirewallBuilder from './FirewallBuilder.vue'
import KnowledgeModeration from './KnowledgeModeration.vue'
import LeitnerMode from './LeitnerMode.vue'
import NatTable from './NatTable.vue'
import PortScanner from './PortScanner.vue'
import RoutingTable from './RoutingTable.vue'
import SubnetCalculator from './SubnetCalculator.vue'
import TrainingMode from './TrainingMode.vue'
import TrainingPrivacyNotice from './TrainingPrivacyNotice.vue'
import VideoConsentOverlay from './VideoConsentOverlay.vue'
import VideoPlayer from './VideoPlayer.vue'
import { documentConfirmState, practiseModesOpen, requiredDocumentUrl } from '../utils/requiredContent.js'
import { isPlainLeftClick } from '../utils/plainClick.js'
import RequiredContentSettings from './RequiredContentSettings.vue'
import WiresharkLite from './WiresharkLite.vue'
import { TOOL_CATALOG, courseToolIds } from '../utils/toolCatalog.js'
import { abschlussTabIds, isNoticeCourse, kommunikationTabIds, lernraumTabIds, materialsNextStep, previewsCourseAsStudent } from '../utils/courseView.js'
import { fetchMyNotice, fetchNotice } from '../services/noticeApi.js'
import { confirmDescribedBy as describedByForConfirm, confirmedByResponse, confirmFailure, maySendConfirm, needsOpen as needsDocumentOpen } from '../utils/documentConfirmFlow.js'
import { formatNoticeDate, noticeDocumentsByContent, noticeStatusLabel } from '../utils/noticeView.js'
import { getPassStatus } from '../services/CourseService.js'
import { attemptsLeft } from '../utils/certificationCycle.js'
import { nextStartFor, nextStartText, waitCountdownText, waitSecondsUntil } from '../utils/examWait.js'
import { CONTENT_LANGUAGES } from '../utils/contentLanguages.js'
import { moveTablistFocus } from '../utils/tablistKeydown.js'

// Placeholder values are shown as written: Vue escapes {{ }} and attributes itself; the default
// escaping of @nextcloud/l10n would show "Netzwerk &amp; Sicherheit" (GitHub #87 / #92 review).
const RAW = { escape: false, sanitize: false }

export default {
	name: 'CourseTabLernraum',

	// GitHub #92: declared (the #65 ratchet); the older events are still in its baseline
	emits: ['guide', 'all-pools-loaded', 'course-patched', 'error', 'exam-closed', 'gate-updated', 'knowledge-pending-count', 'mode-activated', 'openPool', 'pool-selected', 'refresh-course-detail', 'tab-change', 'videos-available'],

	components: {
		// GitHub #110: created on first use (the build inlines it into the one bundle)
		MaterialReader: defineAsyncComponent(() => import('./MaterialReader.vue')),
		AuthFlowSimulator,
		CertPoolResult,
		DnsResolver,
		FirewallBuilder,
		NcButton,
		NcCheckboxRadioSwitch,
		NcEmptyContent,
		NcLoadingIcon,
		NcModal,
		NcNoteCard,
		CourseKnowledgeImport,
		CourseMaterials,
		NoticeDocumentUpload,
		NoticeHeader,
		ExamMode,
		KnowledgeModeration,
		LeitnerMode,
		NatTable,
		PortScanner,
		RoutingTable,
		SubnetCalculator,
		TrainingMode,
		TrainingPrivacyNotice,
		RequiredContentSettings,
		VideoConsentOverlay,
		VideoPlayer,
		WiresharkLite,
	},

	props: {
		courseId: {
			type: Number,
			required: true,
		},
		course: {
			type: Object,
			default: null,
		},
		userRole: {
			type: String,
			required: true,
			validator(value) {
				return ['instructor', 'student'].includes(value)
			},
		},
		// GitHub #35: course membership minus the student view, computed once in CourseDetail.
		actsAsInstructor: {
			type: Boolean,
			default: false,
		},
		coursePools: {
			type: Array,
			default: () => [],
		},
		allPools: {
			type: Array,
			default: () => [],
		},
		activeTab: {
			type: String,
			default: '',
		},
		contentLanguage: {
			type: String,
			default: '',
		},
		fsrsDetailedStats: {
			type: Boolean,
			default: false,
		},
		// The admin's global tool selection; null = no global restriction.
		adminEnabledTools: {
			type: Array,
			default: null,
		},
		// GitHub #35: the admin's AI switch. Knowledge import and text extraction only feed the
		// AI assistant and are left out when it is off.
		aiEnabled: {
			type: Boolean,
			default: false,
		},
		// GitHub #36: the admin's global gamification switch (App.vue → CourseDetail). Default on.
		gamificationEnabled: {
			type: Boolean,
			default: true,
		},
	},

	data() {
		return {
			RAW,
			// GitHub #110: the required Markdown document open in the reader
			readerItem: null,
			currentSubTab: '',
			knowledgePendingCount: 0,
			selectedLearningPool: null,
			// GitHub #39: /pass-status for a certified course's Exam tab (null = none / not loaded).
			examPassStatus: null,
			examPassStatusLoading: false,
			// GitHub #92: server minus browser clock from the pass status, and the ticking server time
			// for the waits on the pool list
			examClockOffset: 0,
			examNowSeconds: 0,
			examWaitTimer: null,
			poolQuestionCounts: {},
			loadingLearningPoolId: null,
			showAddPoolModal: false,
			poolsLoading: false,
			poolModalError: '',
			availablePoolsState: [],
			savingPool: false,
			showRemovePoolModal: false,
			removingPool: null,
			showPoolRulesModal: false,
			editingPoolRules: null,
			poolRulesError: '',
			savingPoolRules: false,
			poolRulesForm: {
				examRelevant: false,
				required: true,
				requiredEnforced: false,
				filterExamKey: '',
				filterChapterKey: '',
				filterQuestionIdsText: '',
				examQuestions: '',
				examMinutes: '',
			},
			selectedPoolIds: [],
			loadingCurriculum: false,
			savingCurriculum: false,
			curriculumSaved: false,
			curriculumEnabled: false,
			selectedChapterKeys: [],
			curriculumAvailableChapters: [],
			activeToolId: '',
			courseVideos: [],
			videoStatus: {},
			documentPending: {},
			// GitHub #86: an "Open" click whose recorded open is not read back yet
			documentOpenPending: false,
			videosLoaded: false,
			videosLoadFailed: false,
			// GitHub #75: bumped when the "Required" column changed, so the settings reload
			requiredReloadKey: 0,
			// Course type "notice": the instructors' view of the notice (NoticeService::managerView)
			noticeView: null,
			noticeLoadError: false,
			// Course type "notice": the learner's view (NoticeReportService::forLearner)
			noticeMe: null,
			// bumped after an upload or a new version, so the document list reads the files again
			noticeMaterialsKey: 0,
		}
	},

	computed: {
		// GitHub #35: the course membership decides, never the global role — an instructor who is
		// a student in a colleague's course got the instructor sub-tabs there. CourseDetail computes
		// the flag once (membership + student view) and passes it down.
		isInstructor() {
			return this.actsAsInstructor
		},
		isNotice() {
			return isNoticeCourse(this.course)
		},
		// the notice editor is needed while an instructor looks at the notice's documents
		needsNoticeView() {
			return this.isNotice && this.isInstructor && this.currentSubTab === 'materials'
		},
		// the learner's own state of the notice (text, due dates, versions)
		needsMyNotice() {
			return this.isNotice && !this.isInstructor && this.currentSubTab === 'materials'
		},
		/** Course type "notice": the learner's state per document, by content id. */
		noticeDocuments() {
			return noticeDocumentsByContent(this.noticeMe)
		},
		visibleSubTabs() {
			const labels = {
				pools: t('learning', 'Pools'),
				tools: t('learning', 'Werkzeuge'),
				curriculum: t('learning', 'Themen'),
				materials: t('learning', 'Lernmaterial'),
				knowledge: t('learning', 'Wissen') + (this.knowledgePendingCount > 0 ? ' (' + this.knowledgePendingCount + ')' : ''),
				training: t('learning', 'Training'),
				leitner: t('learning', 'Leitner'),
				exam: t('learning', 'Exam'),
				practice: t('learning', 'Course practice exam'),
			}
			return lernraumTabIds(this.course, {
				actsAsInstructor: this.isInstructor,
				hasCourseTools: this.courseToolTabs.length > 0,
				hasVideos: this.courseVideos.length > 0,
				aiEnabled: this.aiEnabled,
			}).map((id) => ({ id, label: labels[id] }))
		},
		/** The learner's Lernraum has no area at all (every mode, the material and the tools are off). */
		nothingOffered() {
			return !this.isInstructor && this.visibleSubTabs.length === 0
		},
		selectedLearningPoolQuestionCount() {
			if (!this.selectedLearningPool) {
				return 0
			}
			return this.poolQuestionCounts[this.selectedLearningPool.pool_id]
				?? this.selectedLearningPool.question_count
				?? 0
		},
		// GitHub #47: the questions the course exam really draws from (no paused or out-of-scope
		// ones), so the card never names more than the exam asks. Older servers send no count.
		selectedLearningPoolExamQuestionCount() {
			const all = this.selectedLearningPoolQuestionCount
			const eligible = this.selectedLearningPool?.exam_question_count
			return eligible == null ? all : Math.min(all, Number(eligible) || 0)
		},
		currentRequiredBlockers() {
			return this.sortedPools
				.filter((pool) => pool.required_enforced && !pool.required_completed)
				.map((pool) => pool.pool_name)
		},
		currentPoolExamOptions() {
			return this.editingPoolRules?.available_filters?.exam_keys || []
		},
		currentPoolChapterOptions() {
			return this.editingPoolRules?.available_filters?.chapters || []
		},
		sortedPools() {
			return [...this.coursePools].sort((a, b) => (a.sort_order || 0) - (b.sort_order || 0))
		},
		availablePools() {
			return this.availablePoolsState
		},
		activeLearningModeLabel() {
			const labels = {
				training: t('learning', 'Training'),
				leitner: t('learning', 'Leitner'),
				exam: t('learning', 'Exam'),
			}
			return labels[this.currentSubTab] || t('learning', 'Choose a learning mode')
		},
		courseToolTabs() {
			const enabledSet = new Set(courseToolIds(this.course, this.adminEnabledTools))
			return TOOL_CATALOG
				.filter((tool) => enabledSet.has(tool.id))
				.map((tool) => ({
					...tool,
					shortLabel: t('learning', tool.shortLabelKey),
				}))
		},
		// GitHub #47: the pool's size bounds its exam question count (the server checks the same).
		poolRulesMaxQuestions() {
			const pool = this.editingPoolRules
			return pool ? Math.max(0, Math.floor(Number(pool.total_question_count ?? pool.question_count) || 0)) : 0
		},
		examQuestionsPlaceholder() {
			const value = this.course && this.course.exam_questions
			return value
				? t('learning', 'Kurs-Vorgabe: {value}', { value })
				: t('learning', 'Nach Poolgröße')
		},
		examMinutesPlaceholder() {
			const value = this.course && this.course.exam_minutes
			return value
				? t('learning', 'Kurs-Vorgabe: {value}', { value })
				: t('learning', 'Nach Fragenzahl')
		},
		practiceConfig() {
			const c = this.course || {}
			return {
				questions: Number(c.practice_questions ?? 20),
				minutes: Number(c.practice_minutes ?? 0),
				passPercent: Number(c.practice_pass_percent ?? 75),
				requiredOnly: c.practice_required_only === true,
			}
		},
		/**
		 * GitHub #35: the certificate rule for the selected pool's exam, or null when the course
		 * does not certify. Same rule as PassCriteriaService::resolveRequiredPoolIds: only required
		 * pools still linked to the course count; with none left, every counting exam counts.
		 */
		examCertification() {
			const c = this.course || {}
			if (!c.cert_enabled || !this.selectedLearningPool) {
				return null
			}
			const linked = new Set(this.coursePools.map((pool) => Number(pool.pool_id)))
			const required = (Array.isArray(c.cert_required_pool_ids) ? c.cert_required_pool_ids : [])
				.map(Number)
				.filter((id) => linked.has(id))
			return {
				passPercent: Number(c.cert_pass_percent ?? 80),
				countsForCertificate: required.length === 0 || required.includes(Number(this.selectedLearningPool.pool_id)),
			}
		},
		// GitHub #35: the "Practice run" card in a pool's exam mode follows the course practice rules.
		poolPracticeConfig() {
			if (!this.course?.practice_enabled) {
				return null
			}
			const { questions, minutes, passPercent } = this.practiceConfig
			return { questions, minutes, passPercent }
		},
		// GitHub #39: only a certified course's Exam tab changes; a missing flag means no certificate.
		showExamCertStatus() {
			return !this.isInstructor && this.currentSubTab === 'exam' && !!this.course?.cert_enabled
		},
		examCertStatus() {
			if (!this.showExamCertStatus || !this.examPassStatus || this.examPassStatus.applicable === false) {
				return null
			}
			return this.examPassStatus
		},
		examCertRequiresPools() {
			return this.examCertStatus?.requirement === 'required_pools'
		},
		// GitHub #92: a valid certificate exists (certificate_issued: not revoked, not expired) and
		// no renewal is open — in the renewal window the renewal exam is the next step
		examCertReady() {
			return this.examCertStatus?.certificate_issued === true
				&& !(Number(this.examCertStatus?.renewal_open_since) > 0)
		},
		// GitHub #92 / #87: the course pools on which this learner has no attempt left in the
		// current cycle and which the certificate still needs
		examExhaustedPools() {
			const status = this.examCertStatus
			if (!status || status.passed === true) {
				return []
			}
			return this.sortedPools
				.filter((pool) => attemptsLeft(status.attempt_policy, pool.pool_id) === 0)
				// the last attempt is counted from its start: while it runs it can be continued
				.filter((pool) => !(status.attempt_policy?.running_pools || []).includes(Number(pool.pool_id)))
				.filter((pool) => !this.examCertRequiresPools || (this.examCertPool(pool) && this.examCertPool(pool).passed !== true))
				.map((pool) => pool.pool_name)
		},
		// GitHub #92: pool_id => next possible start (server seconds) of a counting exam, for the
		// pools that still have attempts left; a pool without attempts shows the warning above.
		examPoolNextStarts() {
			const status = this.examCertStatus
			const out = {}
			if (!status) {
				return out
			}
			for (const pool of this.coursePools) {
				const at = nextStartFor(status.attempt_policy, pool.pool_id)
				if (at !== null && attemptsLeft(status.attempt_policy, pool.pool_id) !== 0) {
					out[pool.pool_id] = at
				}
			}
			return out
		},
		// The timer runs for the list, or for the opened pool only: an exam on pool B must not
		// re-render the Lernraum every second because pool A waits for its daily limit.
		examLatestNextStart() {
			if (this.selectedLearningPool) {
				return this.examPoolNextStarts[this.selectedLearningPool.pool_id] ?? null
			}
			const values = Object.values(this.examPoolNextStarts)
			return values.length > 0 ? Math.max(...values) : null
		},
		isStudentLearningTab() {
			return !this.isInstructor && ['training', 'leitner', 'exam'].includes(this.currentSubTab)
		},
		normalizedCourseVideos() {
			return this.courseVideos
				.map((row) => this.normalizeVideo(row))
				.filter((item) => item.id !== null)
				.sort((a, b) => a.sortOrder - b.sortOrder)
		},
		examGated() {
			return this.course?.video_gate_enabled === true
		},
		// GitHub #75: required documents are listed above; the optional list leaves them out.
		// GitHub #90 (review): also the ones that cannot be opened right now (no documentId, no
		// link), or a compliance document shows up again as "Optional".
		requiredDocumentIdsForLearner() {
			return this.normalizedCourseVideos
				.filter((item) => item.sourceType === 'document')
				.map((item) => item.materialDocumentId ?? item.documentId)
				.filter((id) => id != null)
				.map((id) => Number(id))
		},
		allVideoGatesComplete() {
			if (this.normalizedCourseVideos.length === 0) {
				return true
			}
			return this.normalizedCourseVideos.every((item) => this.isItemComplete(item.id))
		},
		// Fresh-eyes C5: the lock note named Leitner in a course with Leitner off. It names only
		// the practising modes this course has open.
		examLockNote() {
			const open = practiseModesOpen(this.course)
			if (open.training && open.leitner) {
				return t('learning', 'Die Prüfung ist gesperrt, bis du alle Pflichtinhalte abgeschlossen hast. Training und Leitner stehen dir schon offen.')
			}
			if (open.training) {
				return t('learning', 'Die Prüfung ist gesperrt, bis du alle Pflichtinhalte abgeschlossen hast. Training steht dir schon offen.')
			}
			if (open.leitner) {
				return t('learning', 'Die Prüfung ist gesperrt, bis du alle Pflichtinhalte abgeschlossen hast. Leitner steht dir schon offen.')
			}
			return t('learning', 'Die Prüfung ist gesperrt, bis du alle Pflichtinhalte abgeschlossen hast.')
		},
		requiredContentProgress() {
			const total = this.normalizedCourseVideos.length
			const done = this.normalizedCourseVideos.filter((item) => this.isItemComplete(item.id)).length
			return { done, total }
		},
		previewsAsStudent() {
			return previewsCourseAsStudent(this.course, this.isInstructor)
		},
		// GitHub #92: the completion area this viewer has (learners and the student view)
		guideAbschlussTabs() {
			return abschlussTabIds(this.course, { actsAsInstructor: this.isInstructor })
		},
		// GitHub #92: where the result screen of a course exam may lead this viewer
		examGuide() {
			if (this.isInstructor) {
				return null
			}
			return {
				materials: this.isVisibleSubTab('materials'),
				certificate: this.guideAbschlussTabs.includes('summary'),
				askInstructor: kommunikationTabIds(this.course, { actsAsInstructor: false, aiEnabled: this.aiEnabled }).includes('my-questions'),
				// exams that cannot be started now: locked by an enforced pool, or still waiting
				blockedPools: this.coursePools
					.filter((pool) => pool.locked_for_student || this.examPoolWaitSeconds(pool) > 0)
					.map((pool) => Number(pool.pool_id)),
			}
		},
		// GitHub #92: the next step after the learning materials (see materialsNextStep)
		materialsNext() {
			if (this.isInstructor) {
				return null
			}
			return materialsNextStep(this.course, {
				lernraumTabs: this.visibleSubTabs.map((tab) => tab.id),
				abschlussTabs: this.guideAbschlussTabs,
			})
		},
		materialsNextLabel() {
			if (this.materialsNext === 'exam') {
				return t('learning', 'Zur Prüfung')
			}
			if (this.materialsNext === 'summary') {
				return t('learning', 'Weiter zum Abschluss')
			}
			const tab = this.visibleSubTabs.find((entry) => entry.id === this.materialsNext)
			return t('learning', 'Weiter: {area}', { area: tab ? tab.label : '' }, undefined, RAW)
		},
	},

	mounted() {
		if (!this.isInstructor) {
			this.fetchCourseVideos()
		}
		this.ensureActiveToolVisible()
		// GitHub #86: back from the tab with the opened document
		window.addEventListener('focus', this.onPageVisible)
		document.addEventListener('visibilitychange', this.onPageVisible)
	},

	beforeUnmount() {
		window.removeEventListener('focus', this.onPageVisible)
		document.removeEventListener('visibilitychange', this.onPageVisible)
		clearTimeout(this.documentOpenTimer)
		this.stopExamWaitTimer()
		// CourseDetail keeps its own copy of "required content exists" to route the Pflichtinhalte
		// leaf. A remounted Lernraum starts without the list, so a stale true would make CourseDetail
		// pick a leaf this component cannot show yet — the two would disagree until a reload.
		this.$emit('videos-available', false)
	},

	watch: {
		$route() {
			this.syncToolWithRoute()
		},
		needsMyNotice: {
			immediate: true,
			handler(needed) {
				if (needed && this.noticeMe === null) {
					this.loadMyNotice()
				}
			},
		},
		needsNoticeView: {
			immediate: true,
			handler(needed) {
				if (needed && this.noticeView === null) {
					this.loadNoticeView()
				}
			},
		},
		// GitHub #92: tick only while some pool on the list still has to wait; the button opens the
		// pool anyway, and the start stays the server's decision.
		examLatestNextStart: {
			immediate: true,
			handler(latest) {
				this.stopExamWaitTimer()
				if (latest === null) {
					return
				}
				const tick = () => {
					this.examNowSeconds = Date.now() / 1000 + (this.examClockOffset || 0)
					if (this.examNowSeconds >= latest) {
						this.stopExamWaitTimer()
					}
				}
				tick()
				if (this.examNowSeconds < latest) {
					this.examWaitTimer = setInterval(tick, 1000)
				}
			},
		},
		allPools: {
			immediate: true,
			handler(pools) {
				if (Array.isArray(pools) && pools.length > 0) {
					this.availablePoolsState = [...pools]
				} else if (this.availablePoolsState.length === 0) {
					this.availablePoolsState = []
				}
			},
		},
		activeTab: {
			immediate: true,
			handler(tabId) {
				this.syncFromActiveTab(tabId)
			},
		},
		coursePools(newPools) {
			if (!this.selectedLearningPool) {
				return
			}
			const nextPool = newPools.find((pool) => pool.pool_id === this.selectedLearningPool.pool_id)
			if (!nextPool) {
				this.resetLearningPoolSelection()
				return
			}
			this.selectedLearningPool = nextPool
		},
		courseToolTabs() {
			this.ensureActiveToolVisible()
			this.syncToolWithRoute()
		},
		// Entering a certified course's Exam tab (also via deep link or leaving the instructor's
		// student view toggle) reads the certificate state once; returning from an exam is onExamBack.
		showExamCertStatus: {
			immediate: true,
			handler(show) {
				if (show) {
					this.fetchExamPassStatus()
				}
			},
		},
		// The student view can be left (banner) while the course stays open: the sub-tabs follow,
		// and the student-only data is fetched when the view turns into the student one.
		isInstructor(nowInstructor) {
			if (!nowInstructor) {
				this.fetchCourseVideos()
			}
			this.syncFromActiveTab(this.activeTab)
		},
	},

	methods: {
		moveTablistFocus,
		/** Course type "notice": reads the instructors' view of the notice (text, state, documents). */
		async loadNoticeView() {
			this.noticeLoadError = false
			try {
				this.noticeView = await fetchNotice(this.courseId)
			} catch (e) {
				this.noticeLoadError = true
			}
		},
		/**
		 * Course type "notice": the learner's view (text, due dates, versions). An instructor in the
		 * student view gets 404 (nobody assigns the instructors): then the list shows without it.
		 */
		async loadMyNotice() {
			try {
				this.noticeMe = await fetchMyNotice(this.courseId)
			} catch (e) {
				this.noticeMe = null
			}
		},
		noticeStatusLabel,
		/** "Version 2 vom 3.12.2026" for a document of a notice. */
		noticeVersionLine(doc) {
			return t('learning', 'Version {n} vom {date}', { n: doc.version_no, date: formatNoticeDate(doc.version_published_at, this.noticeMe?.timezone) })
		},
		/** The due line of one document: by when, or since when overdue. */
		noticeDueLine(doc) {
			if (!doc.due_at || !['open', 'overdue'].includes(doc.status)) {
				return ''
			}
			return doc.status === 'overdue'
				? t('learning', 'Überfällig seit {date}', { date: formatNoticeDate(doc.due_at, this.noticeMe?.timezone) })
				: t('learning', 'Fällig am {date}', { date: formatNoticeDate(doc.due_at, this.noticeMe?.timezone) })
		},
		/** After an upload or a new version: the notice view and the document list again. */
		async onNoticeDocumentsChanged() {
			this.noticeMaterialsKey++
			await this.loadNoticeView()
		},
		/**
		 * GitHub #39: GET pass-status evaluates (audit event, possibly issuance) and is rate-limited,
		 * so it is read only on entering the Exam tab and after returning from an exam — never per
		 * render or pool change. A failure only costs the state display; the list stays usable.
		 */
		async fetchExamPassStatus() {
			if (this.examPassStatusLoading || !this.courseId) {
				return
			}
			this.examPassStatusLoading = true
			try {
				const status = await getPassStatus(this.courseId)
				const serverTime = Number(status?.server_time)
				this.examClockOffset = Number.isFinite(serverTime) && serverTime > 0 ? serverTime - Date.now() / 1000 : 0
				this.examPassStatus = status && typeof status === 'object' ? status : null
			} catch (e) {
				this.examPassStatus = null
			} finally {
				this.examPassStatusLoading = false
			}
		},
		examPoolWaitSeconds(pool) {
			return waitSecondsUntil(this.examPoolNextStarts[pool.pool_id] ?? null, this.examNowSeconds)
		},
		examPoolWaitText(pool) {
			return waitCountdownText(this.examPoolWaitSeconds(pool))
		},
		examPoolNextStartText(pool) {
			return nextStartText(this.examPoolNextStarts[pool.pool_id] ?? null, this.examNowSeconds, this.examClockOffset)
		},
		// The wait handed to the exam setup screen; null once it is over or unknown.
		examPoolNextStart(pool) {
			return pool && this.examPoolWaitSeconds(pool) > 0 ? this.examPoolNextStarts[pool.pool_id] : null
		},
		stopExamWaitTimer() {
			if (this.examWaitTimer) {
				clearInterval(this.examWaitTimer)
				this.examWaitTimer = null
			}
		},
		examCertPool(pool) {
			if (!this.examCertStatus || !this.examCertRequiresPools || !Array.isArray(this.examCertStatus.pools)) {
				return null
			}
			return this.examCertStatus.pools.find((entry) => Number(entry.pool_id) === Number(pool.pool_id)) || null
		},
		onExamBack() {
			this.resetLearningPoolSelection()
			if (this.showExamCertStatus) {
				this.fetchExamPassStatus()
			}
			// the exam may have unlocked further pools
			this.$emit('exam-closed')
		},
		/** From an exam result to another pool's exam; a pool that is not here (any more) leaves the list. */
		async openNextExam(poolId) {
			this.onExamBack()
			// the finished exam has to be gone first, or the next one would reuse its state
			await this.$nextTick()
			const pool = this.coursePools.find((p) => Number(p.pool_id) === Number(poolId))
			if (pool) {
				await this.selectLearningPool(pool)
				await this.$nextTick()
				// the button that led here is gone; go on at the title of the exam it named
				this.$el?.querySelector?.('.setup-screen .exam-title')?.focus()
			}
		},
		async fetchCourseVideos() {
			// Student-facing gated-content registry + this user's own progress.
			// videoProgress#courseStatus asserts enrollment server-side (non-member → 403,
			// graceful degrade → no "Pflichtinhalte" tab) and returns the registry annotated
			// with covered_pct/completed — WITHOUT the instructor file path (video_ref), which
			// is DSGVO/IDOR-sensitive and only ever served by content_id via the stream endpoint.
			// Vimeo / YouTube rows carry the provider's public video id as embed_id instead.
			this.videosLoaded = false
			this.videosLoadFailed = false
			try {
				const url = generateUrl('/apps/learning/api/video-progress/course/{courseId}', { courseId: this.courseId })
				const response = await axios.get(url)
				this.courseVideos = Array.isArray(response.data?.videos) ? response.data.videos : []
				const status = {}
				for (const row of this.courseVideos) {
					const item = this.normalizeVideo(row)
					if (item.id !== null) {
						status[item.id] = {
							completed: item.completed === true,
							coveredPct: typeof item.coveredPct === 'number' ? item.coveredPct : 0,
						}
					}
				}
				this.videoStatus = status
			} catch (e) {
				// 403 (instructor-gated read) / any error → no Pflichtinhalte tab.
				this.courseVideos = []
				this.videosLoadFailed = e?.response?.status !== 403
			} finally {
				this.videosLoaded = true
				// CourseDetail routes the Pflichtinhalte leaf only while it exists.
				this.$emit('videos-available', this.courseVideos.length > 0)
				// A requested Pflichtinhalte leaf (deep link) could not be shown before the list
				// arrived and fell back to the default; resolve it again now that it is known.
				this.syncFromActiveTab(this.activeTab)
			}
		},
		normalizeVideo(row) {
			if (!row || typeof row !== 'object') {
				return { id: null }
			}
			const rawId = row.id ?? row.content_id ?? row.contentId ?? null
			const id = rawId === null ? null : Number(rawId)
			return {
				id: Number.isFinite(id) ? id : null,
				sourceType: row.source_type ?? row.sourceType ?? 'nc-files',
				ref: row.video_ref ?? row.videoRef ?? row.embed_id ?? row.embedId ?? '',
				title: row.title ?? '',
				durationSeconds: Number(row.duration_seconds ?? row.durationSeconds ?? 0) || 0,
				subtitleRef: row.subtitle_ref ?? row.subtitleRef ?? '',
				sortOrder: Number(row.sort_order ?? row.sortOrder ?? 0) || 0,
				completed: row.completed === true,
				coveredPct: Number(row.covered_pct ?? row.coveredPct ?? 0) || 0,
				documentId: row.document_id ?? null,
				materialDocumentId: row.material_document_id ?? null,
				// GitHub #110: 'markdown' opens in the reader, 'pdf' in a new tab
				documentType: row.document_type ?? null,
				updated: row.updated === true,
				confirmAgain: row.confirm_again === true,
				// GitHub #86: confirm only after opening (course option) and whether it was opened
				openRequired: row.open_required === true,
				opened: row.opened === true,
			}
		},
		defaultVideoTitle(item) {
			if (item.sourceType === 'document') {
				return t('learning', 'Pflichtdokument')
			}
			return t('learning', 'Pflichtvideo')
		},
		documentUrl(item) {
			// GitHub #35 (B4): a required document is a file of the material folder, opened through
			// its download (the server sends its id only while that download serves it). The old
			// Files-app link pointed into the learner's own home, where the file is not.
			return requiredDocumentUrl(this.courseId, item.documentId)
		},
		/** GitHub #86: the confirmation waits for an open of this version in this cycle. */
		needsOpen(item) {
			return needsDocumentOpen(item, this.isItemComplete(item.id))
		},
		confirmDescribedBy(item) {
			return describedByForConfirm(item, { completed: this.isItemComplete(item.id), hasUrl: Boolean(this.documentUrl(item)), previewsAsStudent: this.previewsAsStudent })
		},
		/**
		 * GitHub #86: the file opens in a new tab, whose request records the open. Read the state
		 * again shortly after, and once more when the learner comes back to this tab.
		 */
		onDocumentOpened(item) {
			if (!this.needsOpen(item) || this.previewsAsStudent) {
				return
			}
			this.documentOpenPending = true
			clearTimeout(this.documentOpenTimer)
			this.documentOpenTimer = setTimeout(() => this.refreshDocumentStates(), 1500)
		},
		/**
		 * GitHub #110: a plain click on a required Markdown document opens Learning's reader; a PDF
		 * (or a modified click) keeps the new tab. The reader's request records the open, so the
		 * state is read again when it has loaded, not on a timer.
		 */
		onDocumentLinkClick(event, item) {
			if (item.documentType === 'markdown' && isPlainLeftClick(event)) {
				event.preventDefault()
				this.readerItem = item
				// closed before "loaded" arrives: the close (or the next focus) still reads it again
				if (this.needsOpen(item) && !this.previewsAsStudent) {
					this.documentOpenPending = true
				}
				return
			}
			this.onDocumentOpened(item)
		},
		onReaderClosed() {
			this.readerItem = null
			if (this.documentOpenPending) {
				this.refreshDocumentStates()
			}
		},
		onReaderLoaded(item) {
			if (this.needsOpen(item) && !this.previewsAsStudent) {
				this.refreshDocumentStates()
			}
		},
		onPageVisible() {
			if (this.documentOpenPending && (typeof document === 'undefined' || document.visibilityState !== 'hidden')) {
				this.refreshDocumentStates()
			}
		},
		/** GitHub #86: the learner's states again, without the routing side effects of fetchCourseVideos(). */
		async refreshDocumentStates() {
			try {
				const url = generateUrl('/apps/learning/api/video-progress/course/{courseId}', { courseId: this.courseId })
				const response = await axios.get(url)
				if (!Array.isArray(response.data?.videos)) {
					return
				}
				this.courseVideos = response.data.videos
				for (const row of this.courseVideos) {
					const item = this.normalizeVideo(row)
					if (item.id !== null) {
						this.setItemStatus(item.id, { completed: item.completed === true })
					}
				}
				if (!this.normalizedCourseVideos.some((item) => this.needsOpen(item))) {
					this.documentOpenPending = false
				}
			} catch (e) {
				// the next return to this tab tries again
			}
		},
		documentState(item) {
			return documentConfirmState({ ...item, completed: this.isItemComplete(item.id) })
		},
		isItemComplete(id) {
			return this.videoStatus[id]?.completed === true
		},
		setItemStatus(id, patch) {
			this.videoStatus = {
				...this.videoStatus,
				[id]: { ...(this.videoStatus[id] || {}), ...patch },
			}
		},
		onItemCompleted(id) {
			this.setItemStatus(id, { completed: true, coveredPct: 1 })
		},
		onItemProgress(payload) {
			if (payload && payload.contentId != null) {
				this.setItemStatus(payload.contentId, {
					coveredPct: payload.coveredPct,
					completed: payload.completed === true,
				})
			}
		},
		async markDocumentRead(item) {
			// GitHub #75 (review): a document nobody can open is not confirmed as read
			if (!maySendConfirm(item, { completed: this.isItemComplete(item.id), hasUrl: Boolean(this.documentUrl(item)), previewsAsStudent: this.previewsAsStudent })) {
				return
			}
			this.documentPending = { ...this.documentPending, [item.id]: true }
			try {
				const response = await axios.post(
					generateUrl('/apps/learning/api/video-progress/document-read'),
					{ contentId: item.id },
				)
				// Server decides completion; a 200 with completed flips the gate.
				const completed = confirmedByResponse(response.data)
				this.setItemStatus(item.id, { completed })
				if (completed) {
					this.$emit('gate-updated', { contentId: item.id, completed: true })
					// Course type "notice": the state and due line of the confirmed document
					if (this.isNotice) {
						this.loadMyNotice()
					}
				}
			} catch (e) {
				// GitHub #75 (review): the server could not read the file; nothing was recorded
				const failure = confirmFailure(e)
				if (failure === 'not_opened') {
					// GitHub #86: e.g. the file was replaced since the learner opened it
					this.$emit('error', t('learning', 'Öffne das Dokument zuerst. Danach kannst du es als gelesen bestätigen.'))
					this.refreshDocumentStates()
					return
				}
				this.$emit('error', failure === 'unavailable'
					? t('learning', 'Das Dokument kann gerade nicht geöffnet werden. Es wurde nichts bestätigt. Wende dich bitte an deine Lehrkraft.')
					: t('learning', 'Dokument konnte nicht als gelesen markiert werden.'))
			} finally {
				this.documentPending = { ...this.documentPending, [item.id]: false }
			}
		},
		modeEnabled(key) {
			return (this.course?.mode_config || {})[key] !== false
		},
		defaultSubTab() {
			return this.visibleSubTabs[0]?.id || (this.isInstructor ? 'pools' : '')
		},
		isVisibleSubTab(tabId) {
			return this.visibleSubTabs.some((tab) => tab.id === tabId)
		},
		ensureActiveToolVisible() {
			if (this.courseToolTabs.length === 0) {
				this.activeToolId = ''
				return
			}
			if (!this.courseToolTabs.some((tool) => tool.id === this.activeToolId)) {
				this.activeToolId = this.courseToolTabs[0].id
			}
		},
		syncFromActiveTab(tabId) {
			const resolvedTab = this.isVisibleSubTab(tabId) ? tabId : this.defaultSubTab()
			const previousTab = this.currentSubTab
			this.currentSubTab = resolvedTab
			if (['training', 'leitner', 'exam'].includes(resolvedTab) && previousTab !== resolvedTab) {
				this.selectedLearningPool = null
				this.loadingLearningPoolId = null
			}
			if (resolvedTab === 'tools') {
				this.ensureActiveToolVisible()
				this.syncToolWithRoute()
			}
			if (resolvedTab === 'curriculum' && this.isInstructor) {
				this.fetchCurriculumScope()
			}
		},
		selectSubTab(tabId) {
			if (!this.isVisibleSubTab(tabId) || tabId === this.currentSubTab) {
				return
			}
			if (['training', 'leitner', 'exam'].includes(tabId)) {
				this.$emit('mode-activated', tabId)
			}
			this.$emit('tab-change', tabId)
		},
		/**
		 * GitHub #92: a "next step" button. A Lernraum leaf goes the way of its own pill (the
		 * learning modes report the mode); every leaf goes to CourseDetail, which also opens
		 * other areas (completion, communication) and moves the focus there.
		 *
		 * @param {string} tabId the leaf to open
		 */
		guideTo(tabId) {
			if (['training', 'leitner', 'exam'].includes(tabId) && this.isVisibleSubTab(tabId)) {
				this.$emit('mode-activated', tabId)
			}
			this.$emit('guide', tabId)
		},
		selectTool(toolId) {
			this.activeToolId = toolId
			this.writeToolToRoute()
		},
		/**
		 * The chosen tool is part of the address (?tool=), so a reload or a bookmark opens it again.
		 * Only a tool this course offers is taken from there; anything else is corrected.
		 */
		syncToolWithRoute() {
			const route = this.$route
			if (this.currentSubTab !== 'tools' || this.courseToolTabs.length === 0
				|| Number(route?.params?.id || 0) !== Number(this.courseId)) {
				return
			}
			const requested = route.query?.tool
			if (this.courseToolTabs.some((tool) => tool.id === requested)) {
				this.activeToolId = requested
			} else if (route.params.tab === 'tools') {
				this.writeToolToRoute()
			}
		},
		/** replace, not push: switching tools adds no steps to the browser's back button. */
		writeToolToRoute() {
			if (!this.$router || !this.activeToolId || this.$route?.query?.tool === this.activeToolId) {
				return
			}
			const navigation = this.$router.replace({
				name: 'course-tab',
				params: { id: String(this.courseId), tab: 'tools' },
				query: { ...this.$route?.query, tool: this.activeToolId },
			})
			navigation?.catch?.(() => {})
		},
		openCourseTool(toolId) {
			this.ensureActiveToolVisible()
			if (this.courseToolTabs.some((tool) => tool.id === toolId)) {
				this.activeToolId = toolId
			}
			this.currentSubTab = 'tools'
			this.$emit('tab-change', 'tools')
		},
		handleKnowledgePendingCount(count) {
			this.knowledgePendingCount = Number(count || 0)
			this.$emit('knowledge-pending-count', this.knowledgePendingCount)
		},
		getLearningPoolQuestionCount(pool) {
			return this.poolQuestionCounts[pool.pool_id] ?? pool.question_count ?? 0
		},
		// Fresh-eyes C4: a pool with one question read "1 questions"; Gesamt-Review C4: with the
		// plural forms of each language (ru/uk three, ar six), not just a special case for 1.
		questionCountLabel(count) {
			return n('learning', '%n Frage', '%n Fragen', count)
		},
		poolLanguageCodes(pool) {
			const langs = Array.isArray(pool.available_content_languages) ? pool.available_content_languages : ['de']
			return langs
				.filter((code) => CONTENT_LANGUAGES.includes(code))
				.map((code) => code.toUpperCase())
		},
		poolLanguageSummary(pool) {
			const codes = this.poolLanguageCodes(pool)
			return codes.length > 1 ? codes.join(' | ') : ''
		},
		poolRuleSummary(pool) {
			const summary = []
			if (pool.filter_exam_key) {
				summary.push(t('learning', 'Exam: {value}', { value: pool.filter_exam_key }))
			}
			if (pool.filter_chapter_key) {
				const chapter = (pool.available_filters?.chapters || []).find((item) => item.key === pool.filter_chapter_key)
				summary.push(t('learning', 'Chapter: {value}', { value: chapter?.title || pool.filter_chapter_key }))
			}
			const questionIdCount = Array.isArray(pool.filter_question_ids) ? pool.filter_question_ids.length : 0
			if (questionIdCount > 0) {
				summary.push(t('learning', '{n} fixed questions', { n: questionIdCount }))
			}
			return summary
		},
		parsePoolRuleQuestionIds() {
			return this.poolRulesForm.filterQuestionIdsText
				.split(/[\s,;]+/)
				.map((value) => Number.parseInt(value, 10))
				.filter((value) => Number.isInteger(value) && value > 0)
		},
		/**
		 * GitHub #47: the exam scope fields of the pool rules dialog. Empty = null (course
		 * default); anything else must be a whole number in range, like the server checks.
		 */
		parsePoolRuleExamScope() {
			const parse = (raw) => {
				const text = String(raw ?? '').trim()
				if (text === '') {
					return null
				}
				const value = Number(text)
				return Number.isInteger(value) ? value : NaN
			}
			const questions = parse(this.poolRulesForm.examQuestions)
			const minutes = parse(this.poolRulesForm.examMinutes)
			const maxQuestions = this.poolRulesMaxQuestions
			if (questions !== null && (Number.isNaN(questions) || questions < 1 || (maxQuestions > 0 && questions > maxQuestions))) {
				return { error: maxQuestions > 0
					? t('learning', 'Fragen pro Prüfung: eine ganze Zahl von 1 bis {max}.', { max: maxQuestions })
					: t('learning', 'Fragen pro Prüfung: eine ganze Zahl ab 1.') }
			}
			if (minutes !== null && (Number.isNaN(minutes) || minutes < 1 || minutes > 600)) {
				return { error: t('learning', 'Zeitlimit: eine ganze Zahl von 1 bis 600 Minuten.') }
			}
			return { questions, minutes, error: '' }
		},
		openPoolRulesModal(pool) {
			this.editingPoolRules = { ...pool }
			this.poolRulesError = ''
			this.poolRulesForm = {
				examRelevant: pool.exam_relevant === true,
				// CoursePool serialises `required` as 0/1: `0 !== false` pre-ticked every
				// supplementary pool, and saving any other rule marked it required again.
				required: pool.required === undefined || pool.required === null
					? true
					: pool.required === true || Number(pool.required) === 1,
				requiredEnforced: pool.required_enforced === true,
				filterExamKey: pool.filter_exam_key || '',
				filterChapterKey: pool.filter_chapter_key || '',
				filterQuestionIdsText: Array.isArray(pool.filter_question_ids) ? pool.filter_question_ids.join(', ') : '',
				examQuestions: pool.exam_questions ? String(pool.exam_questions) : '',
				examMinutes: pool.exam_minutes ? String(pool.exam_minutes) : '',
			}
			this.showPoolRulesModal = true
		},
		closePoolRulesModal() {
			this.showPoolRulesModal = false
			this.editingPoolRules = null
			this.poolRulesError = ''
		},
		async savePoolRules() {
			if (!this.editingPoolRules) {
				return
			}
			const examScope = this.parsePoolRuleExamScope()
			if (examScope.error) {
				this.poolRulesError = examScope.error
				return
			}
			this.savingPoolRules = true
			this.poolRulesError = ''
			const url = generateUrl('/apps/learning/api/courses/{courseId}/pools/{poolId}', {
				courseId: this.courseId,
				poolId: this.editingPoolRules.pool_id,
			})
			try {
				await axios.put(url, {
					required: this.poolRulesForm.required,
					requiredEnforced: this.poolRulesForm.required && this.poolRulesForm.requiredEnforced,
					filterExamKey: this.poolRulesForm.filterExamKey || null,
					filterChapterKey: this.poolRulesForm.filterChapterKey || null,
					filterQuestionIds: this.parsePoolRuleQuestionIds(),
					examRelevant: this.poolRulesForm.examRelevant,
					// GitHub #47: always both keys; null = the course default applies.
					examQuestions: examScope.questions,
					examMinutes: examScope.minutes,
				})
				this.closePoolRulesModal()
				this.$emit('refresh-course-detail')
			} catch (err) {
				this.poolRulesError = err.response?.data?.error || t('learning', 'Failed to save pool rules.')
			} finally {
				this.savingPoolRules = false
			}
		},
		async fetchPoolQuestionCount(poolId) {
			const pool = this.coursePools.find((item) => item.pool_id === poolId)
			if (pool && typeof pool.question_count === 'number') {
				this.poolQuestionCounts[poolId] = pool.question_count
				return pool.question_count
			}
			if (this.poolQuestionCounts[poolId] !== undefined) {
				return this.poolQuestionCounts[poolId]
			}

			const url = generateUrl('/apps/learning/api/pools/{poolId}/questions', { poolId })
			const response = await axios.get(url)
			const questionCount = Array.isArray(response.data) ? response.data.length : 0
			this.poolQuestionCounts[poolId] = questionCount
			return questionCount
		},
		async selectLearningPool(pool) {
			if (pool.locked_for_student) {
				this.$emit('error', t('learning', 'Complete all enforced required pools first.'))
				return
			}
			this.loadingLearningPoolId = pool.pool_id
			this.$emit('error', '')
			try {
				await this.fetchPoolQuestionCount(pool.pool_id)
				this.selectedLearningPool = pool
				this.$emit('pool-selected', pool)
			} catch (err) {
				this.$emit('error', t('learning', 'Failed to load pool questions.'))
			} finally {
				this.loadingLearningPoolId = null
			}
		},
		resetLearningPoolSelection() {
			this.selectedLearningPool = null
			this.$emit('pool-selected', null)
		},
		async openAddPoolModal() {
			this.showAddPoolModal = true
			this.poolModalError = ''
			this.selectedPoolIds = []
			if (this.availablePools.length === 0) {
				await this.fetchAllPools()
			}
		},
		onAddPoolModalShowChanged(show) {
			if (!show) {
				this.closeAddPoolModal()
			}
		},
		closeAddPoolModal() {
			this.showAddPoolModal = false
		},
		async fetchAllPools() {
			this.poolsLoading = true
			this.poolModalError = ''
			try {
				const url = generateUrl('/apps/learning/api/pools')
				const response = await axios.get(url)
				if (Array.isArray(response.data)) {
					this.availablePoolsState = response.data
				} else if (response.data && typeof response.data === 'object') {
					this.availablePoolsState = [...(response.data.own || []), ...(response.data.shared || [])]
				} else {
					this.availablePoolsState = []
				}
				this.$emit('all-pools-loaded', this.availablePoolsState)
			} catch (err) {
				this.poolModalError = t('learning', 'Failed to load available pools.')
			} finally {
				this.poolsLoading = false
			}
		},
		isPoolAlreadyAdded(poolId) {
			return this.coursePools.some((pool) => pool.pool_id === poolId)
		},
		/**
		 * GitHub #97: the rule of CourseService::canEditPool(): own pools (no is_shared) and edit
		 * shares may be added to a course, a read share may not. The server still decides.
		 */
		isPoolViewOnly(pool) {
			return !!pool?.is_shared && pool.permission !== 'edit'
		},
		togglePoolSelection(pool) {
			if (this.isPoolAlreadyAdded(pool.id) || this.isPoolViewOnly(pool)) {
				return
			}
			const index = this.selectedPoolIds.indexOf(pool.id)
			if (index >= 0) {
				this.selectedPoolIds.splice(index, 1)
			} else {
				this.selectedPoolIds.push(pool.id)
			}
		},
		async addSelectedPools() {
			if (this.selectedPoolIds.length === 0) {
				return
			}
			this.savingPool = true
			this.poolModalError = ''
			const url = generateUrl('/apps/learning/api/courses/{courseId}/pools', { courseId: this.courseId })
			const baseSortOrder = this.coursePools.length > 0
				? Math.max(...this.coursePools.map((pool) => pool.sort_order || 0)) + 1
				: 0
			const added = []
			try {
				for (let index = 0; index < this.selectedPoolIds.length; index++) {
					await axios.post(url, {
						poolId: this.selectedPoolIds[index],
						sortOrder: baseSortOrder + index,
						required: true,
					})
					added.push(this.selectedPoolIds[index])
				}
				this.selectedPoolIds = []
				this.showAddPoolModal = false
				this.$emit('refresh-course-detail')
			} catch (err) {
				// GitHub #97: say why, in the reader's language; the server's own text is English.
				// The pools added before the failure are in the course: they leave the selection,
				// and the course reloads, so a retry does not fail on them as duplicates.
				const failedId = this.selectedPoolIds[added.length]
				const failedPool = this.availablePools.find((pool) => pool.id === failedId)
				this.selectedPoolIds = this.selectedPoolIds.filter((id) => !added.includes(id))
				if (added.length > 0) {
					this.$emit('refresh-course-detail')
				}
				const reason = this.addPoolErrorText(err)
				this.poolModalError = failedPool
					? t('learning', '„{pool}“ konnte nicht hinzugefügt werden: {reason}', { pool: failedPool.name, reason }, undefined, RAW)
					: reason
			} finally {
				this.savingPool = false
			}
		},
		/** GitHub #97: the server's error code of POST /courses/{id}/pools as a sentence. */
		addPoolErrorText(err) {
			const status = err?.response?.status
			switch (err?.response?.data?.code) {
			case 'pool_view_only':
				return t('learning', 'Nur Besitzer oder Bearbeitende können diesen Pool einem Kurs hinzufügen.')
			case 'pool_not_found':
				return t('learning', 'Den Pool gibt es nicht mehr, oder er ist nicht mehr mit dir geteilt.')
			case 'already_added':
				return t('learning', 'Der Pool ist schon in diesem Kurs.')
			case 'no_permission':
				return t('learning', 'Nur Lehrkräfte dieses Kurses können Pools hinzufügen.')
			case 'course_not_found':
				return t('learning', 'Den Kurs gibt es nicht mehr.')
			}
			if (status === 429) {
				return t('learning', 'Zu viele Anfragen in kurzer Zeit. Bitte warte eine Minute und versuche es dann erneut.')
			}
			if (!err?.response) {
				return t('learning', 'The server could not be reached. Check your connection and try again.')
			}
			return t('learning', 'Failed to add pool to course.')
		},
		confirmRemovePool(pool) {
			this.removingPool = pool
			this.showRemovePoolModal = true
		},
		async removePool() {
			if (!this.removingPool) {
				return
			}

			this.savingPool = true
			try {
				const url = generateUrl('/apps/learning/api/courses/{courseId}/pools/{poolId}', {
					courseId: this.courseId,
					poolId: this.removingPool.pool_id,
				})
				await axios.delete(url)
				this.showRemovePoolModal = false
				this.removingPool = null
				this.$emit('refresh-course-detail')
			} catch (err) {
				this.$emit('error', t('learning', 'Failed to remove pool from course.'))
			} finally {
				this.savingPool = false
			}
		},
		async fetchCurriculumScope() {
			this.loadingCurriculum = true
			try {
				const url = generateUrl('/apps/learning/api/courses/{courseId}/curriculum-scope', { courseId: this.courseId })
				const response = await axios.get(url)
				this.curriculumEnabled = response.data.enabled || false
				this.selectedChapterKeys = response.data.selected_chapter_keys || []
				this.curriculumAvailableChapters = response.data.available_chapters || []
			} catch (err) {
				// Keep the tab usable even if the backend call fails.
			} finally {
				this.loadingCurriculum = false
			}
		},
		async saveCurriculumScope() {
			this.savingCurriculum = true
			this.curriculumSaved = false
			try {
				const url = generateUrl('/apps/learning/api/courses/{courseId}/curriculum-scope', { courseId: this.courseId })
				await axios.put(url, {
					enabled: this.curriculumEnabled,
					chapterKeys: this.selectedChapterKeys,
				})
				this.curriculumSaved = true
				setTimeout(() => {
					this.curriculumSaved = false
				}, 2500)
			} catch (err) {
				// Keep the current selection intact and let the user retry — but say that it
				// failed: the spinner just stopped, and the instructor took it as saved (audit #179).
				this.$emit('error', t('learning', 'Die Kapitelauswahl konnte nicht gespeichert werden.'))
			} finally {
				this.savingCurriculum = false
			}
		},
		toggleChapter(chapterKey, checked) {
			if (checked) {
				if (!this.selectedChapterKeys.includes(chapterKey)) {
					this.selectedChapterKeys = [...this.selectedChapterKeys, chapterKey]
				}
				return
			}
			this.selectedChapterKeys = this.selectedChapterKeys.filter((key) => key !== chapterKey)
		},
		selectAllChapters() {
			this.selectedChapterKeys = this.curriculumAvailableChapters.map((chapter) => chapter.chapter_key)
		},
	},
}
</script>

<style scoped>
/* GitHub #92: the next step on the exam tab */
.exam-next-step {
	margin: 8px 0 12px;
}
.exam-next-step p {
	margin-bottom: 8px;
}
/* GitHub #92: the next step under the required content */
.materials-next-step {
	display: flex;
	justify-content: flex-end;
	margin: 12px 0 20px;
}

.course-tab-lernraum {
	display: flex;
	flex-direction: column;
	gap: 20px;
}

.lernraum-empty {
	padding-block: 24px;
}

.lernraum-subnav {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-bottom: 4px;
}

.lernraum-pill {
	border: 1px solid var(--color-border);
	border-radius: 999px;
	background: var(--color-main-background);
	color: var(--color-text-maxcontrast);
	padding: 8px 14px;
	font-size: 0.88em;
	font-weight: 600;
	cursor: pointer;
	transition: background 0.15s, border-color 0.15s, color 0.15s;
	/* Mobile layout: a pill never shrinks below its label; a long German label (Wissensordner)
	on a very narrow screen breaks inside the pill instead of spilling out of it. */
	flex-shrink: 0;
	max-width: 100%;
	white-space: normal;
	overflow-wrap: anywhere;
}

.lernraum-pill:hover {
	background: var(--color-background-hover);
	color: var(--color-main-text);
}

.lernraum-pill.active {
	border-color: var(--color-primary-element);
	background: color-mix(in srgb, var(--color-primary-element) 12%, transparent);
	color: var(--color-primary-element);
}

.section-header {
	display: flex;
	justify-content: space-between;
	align-items: center;
	margin-bottom: 16px;
}

.section-header h4 {
	margin: 0;
	font-size: 11px;
	text-transform: uppercase;
	letter-spacing: 1px;
	color: var(--color-text-maxcontrast);
	font-weight: 700;
}

.add-pool-btn {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	text-align: center;
}

.pool-list {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.course-pool-help,
.required-lock-note {
	margin-bottom: 12px;
}

.course-tools-callout {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 16px;
	margin-bottom: 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
	background: color-mix(in srgb, var(--color-primary-element) 6%, var(--color-main-background));
}

.course-tools-callout__header h5 {
	margin: 0 0 4px;
	font-size: 14px;
	font-weight: 700;
	color: var(--color-main-text);
}

.course-tools-callout__header p {
	margin: 0;
	font-size: 13px;
	line-height: 1.45;
	color: var(--color-text-maxcontrast);
}

.course-tools-section__header p {
	margin: 4px 0 0 0;
	color: var(--color-text-maxcontrast);
}

.course-tools-grid {
	display: flex;
	flex-wrap: wrap;
	gap: 10px;
}

.course-tool-chip {
	display: inline-flex;
	align-items: center;
	gap: 8px;
	padding: 10px 14px;
	border: 1px solid var(--color-border);
	border-radius: 999px;
	background: var(--color-main-background);
	color: var(--color-main-text);
	font-size: 13px;
	font-weight: 600;
	cursor: pointer;
	transition: transform 0.15s, border-color 0.15s, background 0.15s;
}

.course-tool-chip:hover {
	transform: translateY(-1px);
	border-color: var(--color-primary-element);
	background: var(--color-background-hover);
}

.course-tool-chip__icon {
	font-size: 15px;
}

.sim-nav {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-bottom: 16px;
}

.sim-nav__item {
	display: inline-flex;
	align-items: center;
	gap: 8px;
	padding: 10px 14px;
	border: 1px solid var(--color-border);
	border-radius: 999px;
	background: var(--color-main-background);
	color: var(--color-main-text);
	cursor: pointer;
}

/* Persona sweep C5 (#76 class): the 12 % tint over transparent let the global simulator panel
   (css/style.css, dark) show through, and the label kept --color-main-text: the active tool's
   name was dark on dark (axe 1:1). A solid light primary with its own text colour. */
.sim-nav__item--active {
	border-color: var(--color-primary-element);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}

.sim-nav__icon {
	font-size: 15px;
}

.course-tool-runtime {
	display: flex;
	flex-direction: column;
	gap: 16px;
}

.pool-item {
	display: flex;
	/* Mobile layout: when the badges and buttons do not fit next to the name, they move to a
	second line instead of squeezing the name. */
	flex-wrap: wrap;
	align-items: center;
	gap: 12px;
	padding: 12px 16px;
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
	cursor: pointer;
	transition: transform 0.2s, background 0.15s, box-shadow 0.2s;
}

.pool-item:hover {
	background: var(--color-background-hover);
	transform: translateY(-1px);
	box-shadow: 0 3px 10px color-mix(in srgb, var(--color-main-text) 6%, transparent);
}

.pool-item-loading {
	opacity: 0.7;
}

.pool-item-locked {
	opacity: 0.65;
	cursor: not-allowed;
}

.pool-item-locked:hover {
	transform: none;
	box-shadow: none;
}

.pool-sort-order {
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
	font-weight: 600;
	min-width: 24px;
	flex-shrink: 0;
}

.pool-info {
	flex: 1 1 12rem;
	display: flex;
	flex-direction: column;
	gap: 2px;
	min-width: 0;
}

.pool-name {
	font-weight: 600;
	color: var(--color-main-text);
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

/* GitHub #64: the instructor's pool name is a button that looks like the name; while it has the
   focus the whole row is outlined too. */
.pool-item-open {
	display: block;
	max-width: 100%;
	min-height: 0;
	margin: 0;
	padding: 0;
	border: 0;
	border-radius: 0;
	background: none;
	font: inherit;
	font-weight: 600;
	text-align: start;
	cursor: pointer;
	/* Mobile layout: the name gets its room and wraps instead of ending in an ellipsis. */
	white-space: normal;
	overflow: visible;
	overflow-wrap: anywhere;
}

/* GitHub #79: Nextcloud's core button rule (button:not(.button-vue):hover/:focus) painted a square
   block behind the pool name; the whole row reacts to the pointer already, so the name has no
   hover background of its own. */
.pool-item-open:hover,
.pool-item-open:focus,
.pool-item-open:active {
	background: none;
}

.pool-item:has(.pool-item-open:focus-visible) {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
}

.pool-questions {
	font-size: 0.85em;
	color: var(--color-text-maxcontrast);
}

.pool-meta-row {
	display: flex;
	align-items: center;
	gap: 8px;
	flex-wrap: wrap;
}

/* GitHub #92 */
.pool-exam-wait {
	display: block;
	margin-top: 2px;
	font-size: 0.9em;
	font-variant-numeric: tabular-nums;
	color: var(--color-text-maxcontrast);
}

.pool-language-summary {
	font-size: 0.76em;
	font-weight: 700;
	letter-spacing: 0.04em;
	color: var(--color-primary-element);
	white-space: nowrap;
}

.pool-badges {
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
	min-width: 0;
}

/* GitHub #39: certificate state in a certified course's Exam tab (logical properties for RTL). */
.exam-cert-summary {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 16px;
	margin-block-end: 12px;
	color: var(--color-text-maxcontrast);
}

.exam-cert-status {
	display: flex;
	flex-wrap: wrap;
	justify-content: flex-end;
	gap: 4px 12px;
	min-width: 0;
}

@media (max-width: 600px) {
	.pool-item--cert {
		flex-wrap: wrap;
	}

	.pool-item--cert .exam-cert-status {
		flex-basis: 100%;
		justify-content: flex-start;
	}
}

.required-badge {
	display: inline-block;
	padding: 2px 8px;
	border-radius: 10px;
	font-size: 0.75em;
	font-weight: 600;
	background: var(--color-warning);
	color: var(--color-warning-text, var(--color-warning));
	white-space: nowrap;
}

.required-enforced-badge {
	background: var(--color-error);
	color: var(--color-error-text, var(--color-error));
}

.exam-relevant-badge {
	background: var(--color-success);
	color: var(--color-success-text, var(--color-success));
}

.filter-badge {
	display: inline-block;
	padding: 2px 8px;
	border-radius: 10px;
	font-size: 0.75em;
	font-weight: 600;
	background: color-mix(in srgb, var(--color-primary-element) 12%, transparent);
	color: var(--color-primary-element);
	white-space: nowrap;
}

.pool-rules-btn,
.remove-pool-btn {
	flex-shrink: 0;
}

.remove-pool-btn:hover {
	color: var(--color-error-text, var(--color-error));
}

.curriculum-section {
	padding: 12px 0 0;
	max-width: 720px;
}

.curriculum-header h3 {
	font-size: 20px;
	font-weight: 600;
	margin-bottom: 8px;
}

.curriculum-desc {
	color: var(--color-text-maxcontrast);
	margin-bottom: 20px;
	font-size: 14px;
	line-height: 1.5;
}

.curriculum-loading {
	display: flex;
	justify-content: center;
	padding: 40px;
}

.curriculum-toggle {
	margin-bottom: 20px;
}

.curriculum-chapters {
	border: 1px solid var(--color-border);
	border-radius: 12px;
	padding: 16px;
	margin-bottom: 20px;
}

.curriculum-empty {
	color: var(--color-text-maxcontrast);
	font-size: 14px;
	text-align: center;
	padding: 20px;
}

.curriculum-select-actions {
	display: flex;
	gap: 8px;
	margin-bottom: 12px;
}

.curriculum-chapter-row {
	padding: 6px 0;
	border-bottom: 1px solid var(--color-border-dark);
}

.curriculum-chapter-row:last-child {
	border-bottom: none;
}

.chapter-title {
	font-size: 14px;
}

.chapter-order {
	font-size: 12px;
	color: var(--color-text-maxcontrast);
	margin-inline-start: 8px;
}

.curriculum-actions {
	display: flex;
	align-items: center;
	gap: 12px;
}

.curriculum-saved-hint {
	font-size: 13px;
	color: var(--color-success-text, var(--color-success));
	font-weight: 600;
}

.tab-content {
	padding: 4px 0 0;
}

.student-videos-section {
	display: flex;
	flex-direction: column;
	gap: 16px;
}

.video-gate-note {
	margin: 0;
}

/* GitHub #75: required content, optional files and the privacy notice in one tab */
.materials-heading {
	margin: 8px 0 0;
}

.materials-optional-note,
.materials-progress {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.materials-privacy {
	margin-top: 8px;
}

.materials-required-settings {
	margin-top: 32px;
	padding-top: 16px;
	border-top: 1px solid var(--color-border);
}

/* Course type "notice": state, version and due date of a document (logical properties for RTL) */
.video-item__notice-meta {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 4px 12px;
	margin-block: 4px;
	color: var(--color-text-maxcontrast);
}

.notice-status-chip {
	border: 1px solid transparent;
	padding-block: 2px;
	padding-inline: 8px;
	border-radius: var(--border-radius-pill);
	font-weight: 600;
	background: var(--color-background-dark);
	color: var(--color-main-text);
}

.notice-status-chip--on_time,
.notice-status-chip--late {
	background: var(--color-main-background);
	border: 1px solid var(--color-success);
	color: var(--color-success-text);
}

.notice-status-chip--overdue {
	background: var(--color-main-background);
	border: 1px solid var(--color-error);
	color: var(--color-error-text);
}

.video-item__notice {
	margin: 0;
	padding: 6px 10px;
	border-inline-start: 3px solid var(--color-warning);
	color: var(--color-main-text);
	background: color-mix(in srgb, var(--color-warning) 10%, var(--color-main-background));
	border-radius: var(--border-radius-small, 4px);
}

.video-item-list {
	list-style: none;
	margin: 0;
	padding: 0;
	display: flex;
	flex-direction: column;
	gap: 16px;
}

.video-item {
	display: flex;
	flex-direction: column;
	gap: 10px;
	padding: 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-main-background);
}

.video-item__header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
}

.video-item__title {
	font-weight: 600;
	color: var(--color-main-text);
}

.video-item__status {
	font-size: 0.8em;
	font-weight: 700;
	padding: 2px 10px;
	border-radius: 999px;
	white-space: nowrap;
}

.video-item__status--done {
	background: var(--color-success);
	color: var(--color-success-text, var(--color-success));
}

.video-item__status--pending {
	background: var(--color-warning);
	color: var(--color-warning-text, var(--color-warning));
}

.video-item__hint {
	margin: 0;
	color: var(--color-text-maxcontrast);
	font-size: 0.95em;
}

.video-item__document {
	display: flex;
	align-items: center;
	gap: 12px;
	flex-wrap: wrap;
}

.video-item__doc-link {
	display: inline-flex;
	align-items: center;
	min-height: 24px;
	/* underlined: the accent colour is each person's own setting and can be grey */
	color: var(--color-primary-element);
	font-weight: 600;
	text-decoration: underline;
}

.modal-content {
	padding: 24px;
	min-width: 320px;
}

.modal-content h3 {
	margin: 0 0 20px 0;
	font-size: 1.2em;
	font-weight: 700;
	color: var(--color-main-text);
}

.modal-error {
	margin-bottom: 16px;
}

.pool-select-list {
	display: flex;
	flex-direction: column;
	gap: 8px;
	max-height: 420px;
	overflow-y: auto;
}

.pool-select-item {
	display: flex;
	justify-content: space-between;
	align-items: center;
	padding: 12px 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
	cursor: pointer;
	transition: background 0.15s;
}

.pool-select-item:hover:not(.disabled) {
	background: var(--color-background-hover);
}

.pool-select-item.selected {
	border-color: var(--color-primary-element);
	background: var(--color-primary-element-light);
}

.pool-select-item.disabled {
	opacity: 0.5;
	cursor: not-allowed;
}

/* GitHub #97: a view-only pool reads as unavailable without opacity or a darker background, which
   both take its grey text below 4.5:1 (maxcontrast is only promised on the main background); the
   dashed border, the cursor, the tag and the reason carry it. */
.pool-select-item.view-only {
	cursor: not-allowed;
	border-style: dashed;
}

.pool-select-item.view-only .pool-select-name {
	color: var(--color-text-maxcontrast);
}

.pool-view-only-reason {
	font-size: 0.85em;
	color: var(--color-text-maxcontrast);
}

.pool-view-only-badge {
	padding: 3px 10px;
	border-radius: 6px;
	font-size: 11px;
	font-weight: 600;
	flex-shrink: 0;
	/* the "View only" badge of Pools › Shared with me */
	background: var(--color-background-hover);
	color: var(--color-primary-element);
	border: 1px solid var(--color-primary-element);
}

.pool-add-confirm {
	display: flex;
	justify-content: flex-end;
	padding-top: 8px;
}

.pool-select-info {
	display: flex;
	flex-direction: column;
	gap: 2px;
	min-width: 0;
}

.pool-select-name {
	font-weight: 600;
	color: var(--color-main-text);
}

.pool-select-desc {
	font-size: 0.85em;
	color: var(--color-text-maxcontrast);
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.pool-already-added {
	font-size: 0.8em;
	color: var(--color-text-maxcontrast);
	font-style: italic;
	flex-shrink: 0;
}

.pool-check {
	font-size: 1.1em;
	color: var(--color-primary-element);
	font-weight: 700;
	flex-shrink: 0;
}

.rules-pool-name {
	margin: -8px 0 16px;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.rules-field {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin-bottom: 16px;
}

/* GitHub #88: Nextcloud's core style gives every textarea (and on NC 33 every select) a width of
   130px, which the column's stretch cannot override. The fields of Pool rules span the column. */
.rules-field select,
.rules-field textarea {
	width: 100%;
	max-width: 100%;
	box-sizing: border-box;
}

/* GitHub #47: exam scope of the pool in this course */
.rules-exam-scope {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: 12px;
	margin-inline: 0;
}

.rules-exam-scope legend {
	font-weight: 600;
	padding-inline: 4px;
}

.rules-exam-scope__inputs {
	display: flex;
	flex-wrap: wrap;
	gap: 12px;
}

.rules-exam-scope__input {
	display: flex;
	flex-direction: column;
	gap: 4px;
	flex: 1 1 160px;
	min-width: 0;
}

.rules-exam-scope__input input {
	width: 100%;
	max-width: 200px;
}

.rules-checkbox {
	display: flex;
	align-items: flex-start;
	gap: 10px;
	cursor: pointer;
}

.rules-help {
	margin: 0;
	font-size: 0.85em;
	color: var(--color-text-maxcontrast);
}

.modal-actions {
	display: flex;
	justify-content: flex-end;
	gap: 8px;
	margin-top: 24px;
	padding-top: 16px;
	border-top: 1px solid var(--color-border);
}

/* Mobile layout: phone tap targets (Nextcloud's mobile breakpoint). The sub-tabs wrap into a
   second row (.lernraum-subnav keeps flex-wrap) instead of a squeezed sideways strip. */
@media (max-width: 1024px) {
	.lernraum-pill,
	.pool-item-open,
	.video-item__doc-link {
		min-height: 44px;
	}

	.pool-item-open {
		display: flex;
		align-items: center;
	}
}

@media (max-width: 768px) {
	.section-header {
		flex-direction: column;
		align-items: flex-start;
		gap: 8px;
	}

	.modal-content {
		padding: 16px;
		min-width: unset;
	}

	.pool-select-list {
		max-height: 300px;
	}
}

@media (prefers-reduced-motion: reduce) {
	.pool-item:hover {
		transform: none;
	}
}
</style>
