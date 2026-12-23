<template>
	<div class="course-tab-verwaltung">
		<div class="verwaltung-subnav" role="tablist" @keydown="moveTablistFocus" :aria-label="t('learning', 'Verwaltung Bereiche')">
			<button
				v-for="tab in visibleSubTabs"
				:key="tab.id"
				type="button"
				class="verwaltung-pill"
				:class="{ active: currentSubTab === tab.id }"
				role="tab"
				:aria-selected="currentSubTab === tab.id ? 'true' : 'false'"
				@click="selectSubTab(tab.id)">
				{{ tab.label }}
			</button>
		</div>

		<!-- Mode Config -->
		<div v-if="currentSubTab === 'mode-config'" class="tab-content mode-config-section">
			<nav class="rule-jumps" :aria-label="t('learning', 'Kursregeln')">
				<a href="#rule-modes" @click.prevent="jumpToRule">{{ t('learning', 'Lernmodi') }}</a>
				<a href="#rule-tools" @click.prevent="jumpToRule">{{ t('learning', 'Werkzeuge') }}</a>
				<a v-if="leitnerModeOn" href="#rule-sprint" @click.prevent="jumpToRule">{{ t('learning', 'Sprint') }}</a>
				<a href="#rule-talk" @click.prevent="jumpToRule">{{ t('learning', 'Talk-Raum') }}</a>
				<a href="#exam-date-heading" @click.prevent="jumpToRule">{{ t('learning', 'Prüfungstermin') }}</a>
				<a href="#rule-maintenance" @click.prevent="jumpToRule">{{ t('learning', 'Wartungsmodus') }}</a>
				<a v-if="abenteuerModeOn" href="#rule-campaigns" @click.prevent="jumpToRule">{{ t('learning', 'Kampagnen') }}</a>
				<a href="#rule-cert" @click.prevent="jumpToRule">{{ t('learning', 'Zertifizierung') }}</a>
				<a href="#rule-scope" @click.prevent="jumpToRule">{{ t('learning', 'Prüfungsumfang') }}</a>
				<a href="#rule-practice" @click.prevent="jumpToRule">{{ t('learning', 'Probeprüfung') }}</a>
			</nav>
			<h3 id="rule-modes" tabindex="-1">{{ t('learning', 'Kursregeln — Lernmodi') }}</h3>
			<p class="mode-config-hint">{{ t('learning', 'Deaktivierte Modi werden Studierenden nicht angezeigt.') }}</p>
			<p class="mode-config-hint" data-test="gamification-note">{{ t('learning', 'Gamification (XP, Abzeichen, Serien, Missionen) schaltet die Server-Administration für alle Kurse ein oder aus. Diese Modi bleiben auch ohne Gamification nutzbar, es gibt dann nur keine XP und Abzeichen dafür.') }}</p>
			<div class="mode-toggles">
				<div v-for="mode in primaryModeKeys" :key="mode.key" class="mode-toggle-row mode-toggle-row--described">
					<label class="mode-toggle-label">
						<input
							type="checkbox"
							:checked="modeConfigLocal[mode.key] !== false"
							:aria-describedby="'mode-desc-' + mode.key"
							@change="toggleMode(mode.key, $event.target.checked)" />
						{{ mode.label }}
					</label>
					<small :id="'mode-desc-' + mode.key" class="mode-config-note mode-description" :data-test="'mode-desc-' + mode.key">
						<strong v-if="mode.key === 'course_summary' && certEnabledSaved && modeConfigLocal.course_summary === false" class="mode-description__state" data-test="summary-visible-by-cert">{{ t('learning', 'Sichtbar wegen Zertifizierung.') }}</strong>
						{{ mode.description }}
					</small>
				</div>
			</div>
			<!-- GitHub #36: without gamification the competition modes sit in a collapsed area; the
				heading counts the active ones, so nothing stays switched on unseen. -->
			<details v-if="!gamificationEnabled" class="game-modes" data-test="game-modes">
				<summary class="game-modes__summary">
					<span class="game-modes__heading">
						<span class="game-modes__title">{{ t('learning', 'Spielmodi') }}</span>
						<span class="game-modes__count" data-test="game-modes-count">{{ t('learning', '{n} aktiv', { n: activeGameModeCount }) }}</span>
					</span>
				</summary>
				<div class="mode-toggles game-modes__list">
					<div v-for="mode in gameModeKeys" :key="mode.key" class="mode-toggle-row mode-toggle-row--described">
						<label class="mode-toggle-label">
							<input
								type="checkbox"
								:checked="modeConfigLocal[mode.key] !== false"
								:aria-describedby="'mode-desc-' + mode.key"
								@change="toggleMode(mode.key, $event.target.checked)" />
							{{ mode.label }}
							<span v-if="modeConfigLocal[mode.key] !== false" class="game-modes__active" :data-test="'game-mode-active-' + mode.key">{{ t('learning', 'Aktiv') }}</span>
						</label>
						<small :id="'mode-desc-' + mode.key" class="mode-config-note mode-description" :data-test="'mode-desc-' + mode.key">{{ mode.description }}</small>
					</div>
				</div>
			</details>
			<NcButton variant="primary" :disabled="savingModeConfig" @click="saveModeConfig">
				{{ savingModeConfig ? t('learning', 'Saving...') : t('learning', 'Save') }}
			</NcButton>
			<NcNoteCard v-if="modeConfigSaved" type="success" class="mode-config-saved">{{ t('learning', 'Saved.') }}</NcNoteCard>

			<div class="tool-config-section">
				<h3 id="rule-tools" tabindex="-1">{{ t('learning', 'Kursregeln — Werkzeuge') }}</h3>
				<label class="mode-toggle-label tools-master-toggle">
					<input
						type="checkbox"
						data-test="tools-master"
						:checked="toolsSwitchedOn"
						aria-describedby="tools-master-desc"
						@change="toggleMode('tools', $event.target.checked)" />
					{{ t('learning', 'Simulator-Werkzeuge in diesem Kurs anzeigen') }}
				</label>
				<p id="tools-master-desc" class="mode-config-hint">{{ t('learning', 'Ausgeschaltet sehen die Lernenden keinen Werkzeuge-Bereich und keine Werkzeug-Hinweise im Lernraum. Deine Auswahl der einzelnen Werkzeuge bleibt gespeichert.') }}</p>
				<details v-if="toolsSwitchedOn" ref="toolPicker" class="game-modes tool-picker"
					:open="toolPickerOpen" @toggle="toolPickerOpen = $event.target.open">
					<summary class="game-modes__summary">
						<span class="game-modes__heading">
							<span>{{ t('learning', 'Werkzeuge auswählen') }}</span>
							<span class="game-modes__count">{{ loadingToolConfig ? t('learning', 'Loading...') : t('learning', '{n} aktiv', { n: activeToolCount }) }}</span>
						</span>
					</summary>
					<p class="mode-config-hint">{{ t('learning', 'Hier kannst du die acht Simulatoren pro Kurs einschränken. Global deaktivierte Werkzeuge bleiben gesperrt.') }}</p>
					<div v-if="loadingToolConfig" class="loading-hint">{{ t('learning', 'Loading...') }}</div>
					<div v-else class="mode-toggles" data-test="tool-list">
						<div v-for="tool in toolConfigKeys" :key="tool.key" class="mode-toggle-row">
							<label class="mode-toggle-label">
								<input
									type="checkbox"
									:checked="toolConfigLocal[tool.key] !== false"
									:disabled="!isAdminToolEnabled(tool.key)"
									@change="toggleCourseTool(tool.key, $event.target.checked)" />
								{{ tool.label }}
							</label>
							<small v-if="!isAdminToolEnabled(tool.key)" class="mode-config-note">{{ t('learning', 'Global deaktiviert') }}</small>
						</div>
					</div>
				</details>
				<NcButton v-if="showToolSave" variant="primary" :disabled="savingToolConfig || loadingToolConfig" @click="saveToolConfig">
					{{ savingToolConfig ? t('learning', 'Saving...') : t('learning', 'Save tools') }}
				</NcButton>
				<NcNoteCard v-if="toolConfigSaved" type="success" class="mode-config-saved">{{ t('learning', 'Saved.') }}</NcNoteCard>
			</div>

			<div v-if="leitnerModeOn" class="sprint-config tool-config-section" data-test="leitner-sprint">
				<h3 id="rule-sprint" tabindex="-1">{{ t('learning', 'Leitner Sprint-Modus') }}</h3>
				<p class="mode-config-hint">{{ t('learning', 'Sprint-Intervalle verkürzen die Wiederholungszeiten (4h/12h/1d/2d statt 1d/3d/7d/14d). Ideal für Intensivkurse.') }}</p>
				<label class="mode-toggle-label">
					<input type="checkbox" v-model="leitnerSprint" @change="saveLeitnerSprint" />
					{{ t('learning', 'Sprint-Modus aktivieren') }}
				</label>
			</div>

			<div class="talk-config tool-config-section">
				<h3 id="rule-talk" tabindex="-1">{{ t('learning', 'Talk-Raum') }}</h3>
				<p class="mode-config-hint">{{ t('learning', 'Token des NC Talk-Raums eintragen (z.B. abc123xyz aus der Talk-URL).') }}</p>
				<div class="talk-token-row">
					<input type="text" v-model="talkRoomToken" :placeholder="t('learning', 'Talk-Token')" maxlength="255" class="talk-token-input" />
					<NcButton variant="primary" @click="saveTalkRoomToken" :disabled="savingTalkToken">
						{{ savingTalkToken ? t('learning', 'Saving...') : t('learning', 'Save') }}
					</NcButton>
				</div>
				<NcNoteCard v-if="talkTokenSaved" type="success" class="mode-config-saved">{{ t('learning', 'Saved.') }}</NcNoteCard>
			</div>

			<div class="exam-date-config tool-config-section">
				<h3 id="exam-date-heading" tabindex="-1">{{ t('learning', 'Prüfungstermin') }}</h3>
				<p class="mode-config-hint">{{ t('learning', 'Nur für den Countdown und die Erinnerungen der Lernenden. Der Termin öffnet oder schließt keine Prüfung.') }}</p>
				<div class="exam-date-row">
					<input v-model="examDateLocal" type="datetime-local" class="exam-date-input" aria-labelledby="exam-date-heading" />
					<NcButton variant="primary" :disabled="savingExamDate" @click="saveExamDate">
						{{ savingExamDate ? t('learning', 'Saving...') : t('learning', 'Save') }}
					</NcButton>
					<NcButton v-if="examDateLocal" :disabled="savingExamDate" @click="clearExamDate">
						{{ t('learning', 'Entfernen') }}
					</NcButton>
				</div>
				<NcNoteCard v-if="examDateSaved" type="success" class="mode-config-saved">{{ t('learning', 'Saved.') }}</NcNoteCard>
			</div>

			<div class="maintenance-config tool-config-section">
				<h3 id="rule-maintenance" tabindex="-1">{{ t('learning', 'Maintenance Mode') }}</h3>
				<p class="mode-config-hint" data-test="maintenance-hint">{{ t('learning', 'Eingeschaltet zeigt das Lern-Dashboard jedes Mitglieds eine Karte „Wartungsmodus“, sobald Leitner-Karten fällig sind. Die Zahl darauf zählt die fälligen Karten aus allen Kursen im Wartungsmodus zusammen. Ihr Knopf startet eine kurze Wiederholung mit höchstens 10 dieser Karten, die mit dem höchsten Vergessensrisiko zuerst. In der normalen Wiederholungs-Warteschlange stehen die Karten dieses Kurses auch ohne den Modus. Ein Kursende wird nicht geprüft: Schalte den Modus ein, wenn der Kurs vorbei ist.') }}</p>
				<label class="mode-toggle-label">
					<input type="checkbox" v-model="maintenanceMode" @change="saveMaintenanceMode" />
					{{ t('learning', 'Wartungskarte im Lern-Dashboard anzeigen') }}
				</label>
				<NcNoteCard v-if="maintenanceModeSaved" type="success" class="mode-config-saved">{{ t('learning', 'Saved.') }}</NcNoteCard>
			</div>

			<div v-if="abenteuerModeOn" class="campaign-config tool-config-section" data-test="adventure-campaigns">
				<h3 id="rule-campaigns" tabindex="-1">{{ t('learning', 'Abenteuer-Kampagnen') }}</h3>
				<p class="mode-config-hint">{{ t('learning', 'Wähle, welche Kampagnen Lernende im Abenteuer sehen. Zur Auswahl stehen nur spielbare Kampagnen. Keine Auswahl = alle spielbaren.') }}</p>
				<NcNoteCard v-if="noStoredCampaignPlayable" type="warning" data-test="campaigns-none-playable">
					{{ t('learning', 'Von den gespeicherten Kampagnen ist keine spielbar. Lernende sehen im Abenteuer deshalb gerade keine Kampagne. Wähle neu aus und speichere; ohne Auswahl werden alle spielbaren angezeigt.') }}
				</NcNoteCard>
				<div v-if="loadingCampaignList" class="loading-hint">{{ t('learning', 'Loading...') }}</div>
				<template v-else>
					<div class="campaign-quick-actions">
						<NcButton variant="tertiary" @click="selectAllCampaigns">{{ t('learning', 'Alle auswählen') }}</NcButton>
						<NcButton variant="tertiary" @click="selectRecommendedCampaigns">{{ t('learning', 'Empfohlene auswählen') }}</NcButton>
						<NcButton variant="tertiary" @click="clearCampaignSelection">{{ t('learning', 'Keine (alle verfügbar)') }}</NcButton>
					</div>
					<div class="mode-toggles">
						<div v-for="c in availableCampaigns" :key="c.campaign_id" class="mode-toggle-row">
							<label class="mode-toggle-label">
								<input type="checkbox" :checked="selectedCampaignIds.includes(c.campaign_id)" @change="toggleCampaign(c.campaign_id, $event.target.checked)" />
								{{ c.title }}
							</label>
							<small class="mode-config-note">{{ c.difficulty }}</small>
						</div>
					</div>
					<NcButton variant="primary" :disabled="savingCampaigns || availableCampaigns.length === 0" @click="saveCampaignSelection">
						{{ savingCampaigns ? t('learning', 'Saving...') : t('learning', 'Save') }}
					</NcButton>
					<NcNoteCard v-if="campaignsSaved" type="success" class="mode-config-saved">{{ t('learning', 'Saved.') }}</NcNoteCard>
				</template>
			</div>

			<!-- Zertifizierung (Phase 154) -->
			<div class="cert-config tool-config-section">
				<h3 id="rule-cert" tabindex="-1">{{ t('learning', 'Zertifizierung') }}</h3>
				<NcCheckboxRadioSwitch :model-value="certEnabled" @update:model-value="certEnabled = !!$event">
					{{ t('learning', 'Zertifizierung aktivieren') }}
				</NcCheckboxRadioSwitch>

				<template v-if="certEnabled">
					<!-- GitHub #35: only exams started in the course count; with the exam mode off
						nobody can be certified. A warning, nothing is refused. -->
					<NcNoteCard v-if="certWithoutExamMode" type="warning" data-test="cert-exam-mode-off">
						{{ t('learning', 'Der Lernmodus „Prüfung“ ist in diesem Kurs ausgeschaltet. Zertifikate gibt es nur für Prüfungen, die hier im Kurs gestartet werden. So kann niemand ein Zertifikat erhalten. Schalte oben unter den Lernmodi „Prüfung“ ein und speichere.') }}
					</NcNoteCard>
					<div class="cert-config-field">
						<label for="cert-pass-percent">{{ t('learning', 'Mindest-Score (%)') }}</label>
						<input id="cert-pass-percent"
							type="number"
							:value="certPassPercent"
							min="1"
							max="100"
							class="cert-config-input"
							aria-describedby="cert-pass-percent-desc"
							@input="certPassPercent = $event.target.value"
							@change="certPassPercent = Math.max(1, Math.min(100, parseInt($event.target.value) || 80))" />
						<small id="cert-pass-percent-desc" class="mode-config-note mode-description" data-test="cert-pass-percent-desc">{{ t('learning', 'Ausgestellte Zertifikate bleiben gültig, wenn du den Wert änderst. Bereits abgelegte Prüfungen werden an der neuen Grenze gemessen: Wenn du sie senkst, können Lernende dadurch ein Zertifikat aus einer früheren Prüfung erhalten.') }}</small>
					</div>

					<div v-if="coursePools.length" class="cert-config-field">
						<label>{{ t('learning', 'Pflicht-Pools') }}</label>
						<div class="mode-toggles">
							<div v-for="pool in coursePools" :key="pool.pool_id" class="mode-toggle-row">
								<label class="mode-toggle-label">
									<input
										type="checkbox"
										:checked="certRequiredPoolIds.includes(Number(pool.pool_id))"
										@change="toggleCertPool(pool.pool_id, $event.target.checked)" />
									{{ pool.pool_name }}
								</label>
							</div>
						</div>
					</div>

					<!-- GitHub #75: days, months or years; a year ends on the same date next year -->
					<div class="cert-config-field" data-test="cert-validity">
						<label for="cert-validity-amount">{{ t('learning', 'Gültigkeitsdauer (0 = unbegrenzt)') }}</label>
						<div class="cert-validity-row">
							<input id="cert-validity-amount"
								type="number"
								:value="certValidity.amount"
								min="0"
								class="cert-config-input cert-validity-amount"
								aria-describedby="cert-validity-desc"
								@input="certValidity = { ...certValidity, amount: $event.target.value }"
								@change="certValidity = { ...certValidity, amount: Math.max(0, parseInt($event.target.value) || 0) }" />
							<select
								v-model="certValidity.unit"
								class="cert-config-input cert-validity-unit"
								data-test="cert-validity-unit"
								:aria-label="t('learning', 'Einheit der Gültigkeitsdauer')">
								<option value="days">
									{{ t('learning', 'Tage') }}
								</option>
								<option value="months">
									{{ t('learning', 'Monate') }}
								</option>
								<option value="years">
									{{ t('learning', 'Jahre') }}
								</option>
							</select>
						</div>
						<small id="cert-validity-desc" class="mode-config-note mode-description">{{ t('learning', 'Monate und Jahre zählen nach Kalender: ausgestellt am 16. März, gültig bis 16. März des Folgejahres. Aus dem 29. Februar wird der 28. Februar.') }}</small>
					</div>

					<!-- GitHub #67: "Add to LinkedIn" on the learners' certificates of this course. Saved
						at once, on the last saved mode config (like the Leitner sprint). -->
					<div class="cert-config-field" data-test="cert-linkedin">
						<label class="mode-toggle-label">
							<input
								type="checkbox"
								:checked="linkedinOn"
								:disabled="savingLinkedin"
								aria-describedby="cert-linkedin-desc"
								@change="saveLinkedin($event.target.checked, $event.target)" />
							{{ t('learning', 'Lernenden „Zu LinkedIn hinzufügen“ anbieten') }}
						</label>
						<small id="cert-linkedin-desc" class="mode-config-note mode-description">{{ t('learning', 'Zeigt beim Zertifikat einen Knopf, mit dem Lernende es in ihrem LinkedIn-Profil eintragen. Bei internen Pflichtschulungen meist nicht gewünscht.') }}</small>
					</div>

					<!-- GitHub #95: "Technical details" with the signed credential file (JSON) on the
						learners' certificates of this course. Saved at once, like the LinkedIn switch. -->
					<div class="cert-config-field" data-test="cert-credential-download">
						<label class="mode-toggle-label">
							<input
								type="checkbox"
								:checked="credentialDownloadOn"
								:disabled="savingCredentialDownload"
								aria-describedby="cert-credential-download-desc"
								@change="saveCredentialDownload($event.target.checked, $event.target)" />
							{{ t('learning', 'Digitalen Nachweis (JSON) für Lernende anzeigen') }}
						</label>
						<small id="cert-credential-download-desc" class="mode-config-note mode-description">{{ t('learning', 'Ausgeschaltet sehen Lernende beim Zertifikat den Bereich „Technische Details“ nicht. Der Nachweis bleibt gültig und ist für Lernende weiter über den persönlichen Datenexport erhältlich; Lehrende sehen ihn immer.') }}</small>
					</div>

					<!-- GitHub #43: text, elements, stamp and signature of the course's certificates. -->
					<CertLayoutSettings
						v-model="certLayout"
						:course-id="courseId"
						:course-title="course?.title || ''"
						:required-pool-names="certRequiredPoolNames"
						:pass-percent="Number(certPassPercent)"
						:validity="certValidity" />
				</template>

				<!-- GitHub #47: course default of the exam scope. Outside the certification switch:
					it applies to every exam in the course, certified or not. -->
				<div class="cert-config-field exam-scope-default" data-test="exam-scope-default">
					<h4 id="rule-scope" tabindex="-1">{{ t('learning', 'Prüfungsumfang (Vorgabe für alle Pools)') }}</h4>
					<p class="mode-config-hint">{{ t('learning', 'Gilt für jede Prüfung in diesem Kurs, deren Pool in den Pool-Regeln keinen eigenen Wert hat. Die Fragen werden bei jedem Versuch zufällig aus dem Pool gezogen. Leere Felder: Die Prüfung richtet sich wie bisher nach der Poolgröße.') }}</p>
					<label for="exam-scope-questions">{{ t('learning', 'Fragen pro Prüfung') }}</label>
					<input
						id="exam-scope-questions"
						v-model="examScopeQuestions"
						type="number"
						min="1"
						max="500"
						step="1"
						inputmode="numeric"
						class="cert-config-input exam-scope-input"
						data-test="exam-scope-questions"
						:placeholder="t('learning', 'Nach Poolgröße')" />
					<label for="exam-scope-minutes">{{ t('learning', 'Zeitlimit (Minuten)') }}</label>
					<input
						id="exam-scope-minutes"
						v-model="examScopeMinutes"
						type="number"
						min="1"
						max="600"
						step="1"
						inputmode="numeric"
						class="cert-config-input exam-scope-input"
						data-test="exam-scope-minutes"
						:placeholder="t('learning', 'Nach Fragenzahl')" />
					<!-- How much a learner sees after a graded exam (ExamReviewLevel); practice exams keep the full review. -->
					<label for="exam-review-level">{{ t('learning', 'Auswertung nach der Prüfung') }}</label>
					<select
						id="exam-review-level"
						v-model="examReview"
						class="cert-config-input exam-review-select"
						data-test="exam-review-level"
						aria-describedby="exam-review-level-desc">
						<option value="full">{{ t('learning', 'Vollständig: jede Frage mit der richtigen Antwort') }}</option>
						<option value="wrong">{{ t('learning', 'Nur welche Fragen falsch waren, ohne richtige Antworten') }}</option>
						<option value="score">{{ t('learning', 'Nur die Punktzahl') }}</option>
					</select>
					<small id="exam-review-level-desc" class="mode-config-note mode-description">{{ t('learning', 'Gilt für Prüfungen, die zählen. Die zurückgehaltenen Antworten verlassen den Server nicht. Wo der Kurs Training, Übungsprüfungen oder den KI-Assistenten auf denselben Fragen anbietet, sind die Lösungen dort weiter zu sehen.') }}</small>
					<!-- GitHub #87: only with certification — without a pass mark nobody can fail. -->
					<template v-if="certEnabled">
						<label for="exam-attempt-limit">{{ t('learning', 'Prüfungsversuche pro Pool und Zertifizierungszyklus') }}</label>
						<input
							id="exam-attempt-limit"
							v-model="examAttemptLimit"
							type="number"
							min="1"
							max="50"
							step="1"
							inputmode="numeric"
							class="cert-config-input"
							data-test="exam-attempt-limit"
							aria-describedby="exam-attempt-limit-desc"
							:placeholder="t('learning', 'Unbegrenzt')" />
						<small id="exam-attempt-limit-desc" class="mode-config-note mode-description">{{ t('learning', 'Leer = unbegrenzt. Sind die Versuche aufgebraucht, startet keine weitere Prüfung auf diesem Pool, und die Kursleitung wird benachrichtigt. Sie kann in der Mitgliederliste einen neuen Zertifizierungszyklus öffnen; die bisherigen Versuche bleiben als Nachweis erhalten. Das Tageslimit der Administration gilt zusätzlich.') }}</small>
					</template>
				</div>

				<NcButton
					variant="primary"
					:disabled="certSaving"
					data-test="cert-save"
					@click="saveCertConfig">
					{{ certSaving ? t('learning', 'Saving...') : t('learning', 'Speichern') }}
				</NcButton>
				<NcNoteCard v-if="certSaved" type="success" class="mode-config-saved">{{ t('learning', 'Saved.') }}</NcNoteCard>
			</div>

			<!-- Probeprüfung (Codeberg #9) -->
			<div class="practice-config tool-config-section">
				<h3 id="rule-practice" tabindex="-1">{{ t('learning', 'Probeprüfung') }}</h3>
				<p class="mode-config-hint">{{ t('learning', 'Lernende starten die Probeprüfung selbst. Die Fragen werden bei jedem Versuch neu zufällig aus den Pools des Kurses gezogen. Zusätzlich bietet jeder Pool im Prüfungsmodus einen Probedurchlauf mit denselben Einstellungen, nur aus diesem Pool. Beides zählt nicht für das Zertifikat.') }}</p>
				<NcCheckboxRadioSwitch :model-value="practiceEnabled" @update:model-value="practiceEnabled = !!$event">
					{{ t('learning', 'Probeprüfung anbieten') }}
				</NcCheckboxRadioSwitch>

				<template v-if="practiceEnabled">
					<div class="cert-config-field">
						<label for="practice-questions">{{ t('learning', 'Anzahl Fragen') }}</label>
						<input
							id="practice-questions"
							type="number"
							:value="practiceQuestions"
							min="1"
							max="500"
							class="cert-config-input"
							@input="practiceQuestions = $event.target.value"
							@change="practiceQuestions = Math.max(1, Math.min(500, parseInt($event.target.value) || 20))" />
					</div>
					<div class="cert-config-field">
						<label for="practice-minutes">{{ t('learning', 'Zeitlimit (Minuten, 0 = ohne Zeitlimit)') }}</label>
						<input
							id="practice-minutes"
							type="number"
							:value="practiceMinutes"
							min="0"
							max="600"
							class="cert-config-input"
							@input="practiceMinutes = $event.target.value"
							@change="practiceMinutes = Math.max(0, Math.min(600, parseInt($event.target.value) || 0))" />
					</div>
					<div class="cert-config-field">
						<label for="practice-pass">{{ t('learning', 'Bestehensgrenze (%)') }}</label>
						<input
							id="practice-pass"
							type="number"
							:value="practicePassPercent"
							min="1"
							max="100"
							class="cert-config-input"
							@input="practicePassPercent = $event.target.value"
							@change="practicePassPercent = Math.max(1, Math.min(100, parseInt($event.target.value) || 75))" />
					</div>
					<!-- Codeberg #9 follow-up: keep supplementary pools out of the exam simulation -->
					<NcCheckboxRadioSwitch :model-value="practiceRequiredOnly" @update:model-value="practiceRequiredOnly = !!$event">
						{{ t('learning', 'Nur Pflicht-Pools verwenden') }}
					</NcCheckboxRadioSwitch>
					<p class="mode-config-hint">{{ t('learning', 'Zieht die Fragen nur aus Pools, die als Pflicht markiert sind. Ergänzende Pools bleiben zum freien Üben verfügbar, kommen aber nicht in die Probeprüfung. Für den Probedurchlauf eines Pools gilt diese Einschränkung nicht.') }}</p>
					<NcNoteCard v-if="practiceRequiredOnly && !hasRequiredPools" type="warning">
						{{ t('learning', 'Kein Pool dieses Kurses ist als Pflicht markiert. So kann niemand die Probeprüfung starten. Markiere die prüfungsrelevanten Pools im Lernraum unter den Pool-Regeln als Pflicht.') }}
					</NcNoteCard>
				</template>

				<NcButton variant="primary" :disabled="practiceSaving" @click="savePracticeConfig">
					{{ practiceSaving ? t('learning', 'Saving...') : t('learning', 'Speichern') }}
				</NcButton>
				<NcNoteCard v-if="practiceSaved" type="success" class="mode-config-saved">{{ t('learning', 'Saved.') }}</NcNoteCard>
			</div>
		</div>

		<!-- Schedule -->
		<div v-if="currentSubTab === 'schedule'" class="tab-content schedule-section">
			<h3>{{ t('learning', 'Kurs-Zeitplan') }}</h3>
			<p class="mode-config-hint">{{ t('learning', 'Kapitel mit Start- und Zieldatum planen. Die Lernenden sehen den Zeitplan als Timeline auf ihrem Lern-Dashboard. Die Daten dienen nur der Orientierung: Sie sperren und öffnen nichts.') }}</p>
			<p class="mode-config-hint" data-test="schedule-chapter-help">{{ t('learning', 'Kapitel-Kennung: Stimmt sie mit dem Kapitel-Schlüssel (oder dem Namen) eines Kurs-Pools überein, zeigt die Timeline den Fortschritt der Lernenden in diesem Pool. Vorgeschlagen werden die Kapitel-Schlüssel der Kurs-Pools; freier Text ist erlaubt, dann zeigt die Station nur Titel und Datum.') }}</p>

			<div v-if="loadingSchedule" class="loading-hint">{{ t('learning', 'Loading...') }}</div>

			<!-- After a failed load the editor stays hidden: saving an empty or partial editor would
				replace the stored schedule (setSchedule deletes every row before inserting). -->
			<div v-else-if="scheduleLoadError" class="schedule-load-error" data-test="schedule-load-error">
				<NcNoteCard type="error">{{ t('learning', 'Der Zeitplan konnte nicht geladen werden.') }}</NcNoteCard>
				<NcButton variant="secondary" @click="loadSchedule">
					{{ t('learning', 'Erneut versuchen') }}
				</NcButton>
			</div>

			<template v-else>
				<table v-if="scheduleItems.length" class="schedule-table">
					<thead>
						<tr>
							<th>{{ t('learning', 'Kapitel') }}</th>
							<th>{{ t('learning', 'Kapitel-Kennung') }}</th>
							<th>{{ t('learning', 'Startdatum') }}</th>
							<th>{{ t('learning', 'Zieldatum') }}</th>
							<th />
						</tr>
					</thead>
					<tbody>
						<tr v-for="(item, idx) in scheduleItems" :key="idx">
							<td>
								<input
									v-model="item.chapter_title"
									type="text"
									class="schedule-input schedule-input--title"
									:placeholder="t('learning', 'Kapitelname')" />
							</td>
							<td>
								<input
									v-model.trim="item.chapter_ref"
									type="text"
									maxlength="255"
									list="schedule-chapter-refs"
									class="schedule-input schedule-input--ref"
									data-test="schedule-chapter-ref"
									:aria-label="t('learning', 'Kapitel-Kennung')"
									:placeholder="t('learning', 'z. B. chapter-03')" />
							</td>
							<td>
								<input
									v-model="item.start_date"
									type="date"
									class="schedule-input"
									:aria-label="t('learning', 'Startdatum')" />
							</td>
							<td>
								<input
									v-model="item.target_date"
									type="date"
									class="schedule-input"
									:aria-label="t('learning', 'Zieldatum')" />
							</td>
							<td>
								<button class="schedule-remove-btn" :title="t('learning', 'Entfernen')" @click="removeScheduleRow(idx)">
									&times;
								</button>
							</td>
						</tr>
					</tbody>
				</table>
				<datalist id="schedule-chapter-refs">
					<option v-for="ref in knownChapterRefs" :key="ref" :value="ref" />
				</datalist>

				<div class="schedule-actions">
					<NcButton variant="secondary" @click="addScheduleRow">
						{{ t('learning', '+ Kapitel hinzufuegen') }}
					</NcButton>
					<NcButton variant="primary" :disabled="savingSchedule || !scheduleItems.length" @click="saveSchedule">
						{{ savingSchedule ? t('learning', 'Saving...') : t('learning', 'Zeitplan speichern') }}
					</NcButton>
					<NcButton v-if="scheduleItems.length" variant="error" :disabled="deletingSchedule" @click="deleteSchedule">
						{{ deletingSchedule ? t('learning', 'Deleting...') : t('learning', 'Zeitplan loeschen') }}
					</NcButton>
				</div>
				<NcNoteCard v-if="scheduleSaved" type="success" class="mode-config-saved">{{ t('learning', 'Saved.') }}</NcNoteCard>
			</template>
		</div>

	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import CertLayoutSettings from './CertLayoutSettings.vue'
import { SHOW_KEYS } from '../utils/certificateLayout.js'
import { ALL_TOOL_IDS, TOOL_CATALOG } from '../utils/toolCatalog.js'
import { updateCertConfig, updatePracticeConfig } from '../services/CourseService.js'
import { moveTablistFocus } from '../utils/tablistKeydown.js'
import { validityFromCourse, validityPayload } from '../utils/certValidity.js'

/**
 * The rows the schedule PUT sends. A row without a chapter ID gets one from its title, so two
 * rows can end up with the same ID even though neither input shows it.
 */
function buildSchedulePayload(items) {
	return items.map((item, idx) => ({
		chapter_ref: String(item.chapter_ref || item.chapter_title?.toLowerCase().replace(/\s+/g, '-') || `ch-${idx + 1}`).trim(),
		chapter_title: item.chapter_title || '',
		start_date: item.start_date || null,
		target_date: item.target_date || null,
		sort_order: idx + 1,
	}))
}

/**
 * GitHub #35: the table has a unique index (course_id, chapter_ref) and ScheduleService refuses a
 * repeated ID with a 400 that the editor only showed as "Failed to save schedule".
 */
function firstDuplicateChapterRef(payload) {
	const seen = new Set()
	for (const entry of payload) {
		if (seen.has(entry.chapter_ref)) {
			return entry.chapter_ref
		}
		seen.add(entry.chapter_ref)
	}
	return null
}

/**
 * GitHub #43: the layout fields of Course::jsonSerialize()['cert_layout'] (or the cert-config
 * response's certLayout), with the standard layout for a missing value.
 * @param {object|null} value - server layout
 * @return {{intro: string, show: object, issuer_name: string, signer_name: string, signer_role: string, has_stamp: boolean, has_signature: boolean, logo_id: (string|null), background_id: (string|null), background_builtin: (string|null), background_intensity: number}}
 */
export function certLayoutFromServer(value) {
	const v = value && typeof value === 'object' ? value : {}
	const show = {}
	for (const key of SHOW_KEYS) {
		show[key] = v.show?.[key] !== false
	}
	return {
		intro: typeof v.intro === 'string' ? v.intro : '',
		show,
		// GitHub #77: the course's organisation name for its certificates, '' = the fallback
		issuer_name: typeof v.issuer_name === 'string' ? v.issuer_name : '',
		signer_name: typeof v.signer_name === 'string' ? v.signer_name : '',
		signer_role: typeof v.signer_role === 'string' ? v.signer_role : '',
		has_stamp: v.has_stamp === true,
		has_signature: v.has_signature === true,
		// GitHub #78: the library logo the course uses (its own endpoint, not part of the payload)
		logo_id: typeof v.logo_id === 'string' ? v.logo_id : null,
		// GitHub #93: the background and its strength (own endpoint as well, not part of the payload)
		background_id: typeof v.background_id === 'string' ? v.background_id : null,
		background_builtin: typeof v.background_builtin === 'string' ? v.background_builtin : null,
		background_intensity: Number.isInteger(v.background_intensity) ? v.background_intensity : 100,
	}
}

/**
 * GitHub #43: what updateCertConfig reads from the request (CertLayout::apply): intro, show,
 * issuer_name (#77), signer_name, signer_role. The images are not part of it (own endpoint).
 * @param {object} layout - certLayoutFromServer() shape
 * @return {{intro: string, show: object, issuer_name: string, signer_name: string, signer_role: string}}
 */
export function certLayoutPayload(layout) {
	return {
		intro: layout.intro,
		show: { ...layout.show },
		issuer_name: layout.issuer_name,
		signer_name: layout.signer_name,
		signer_role: layout.signer_role,
	}
}

/**
 * What the save buttons of the course rules store, per section, as form values from a course
 * (Course::jsonSerialize, snake_case). One section = one save button or one immediate switch.
 * The mode switches, the tools and the campaigns are not here: they need more than the course.
 */
const COURSE_SECTIONS = {
	sprint: (c) => ({ leitnerSprint: !!c.leitner_sprint }),
	talk: (c) => ({ talkRoomToken: c.talk_room_token || '' }),
	examDate: (c) => ({ examDateLocal: normalizeExamDate(c.exam_date) }),
	maintenance: (c) => ({ maintenanceMode: !!c.maintenance_mode }),
	cert: (c) => ({
		certEnabled: !!c.cert_enabled,
		certPassPercent: c.cert_pass_percent ?? 80,
		certRequiredPoolIds: Array.isArray(c.cert_required_pool_ids)
			? c.cert_required_pool_ids.map((id) => Number(id))
			: [],
		certValidity: validityFromCourse(c.cert_validity_days, c.cert_validity_months),
		certLayout: certLayoutFromServer(c.cert_layout),
		examScopeQuestions: c.exam_questions ? String(c.exam_questions) : '',
		examScopeMinutes: c.exam_minutes ? String(c.exam_minutes) : '',
		examAttemptLimit: c.exam_attempt_limit ? String(c.exam_attempt_limit) : '',
		examReview: c.exam_review || 'full',
	}),
	practice: (c) => ({
		practiceEnabled: !!c.practice_enabled,
		practiceQuestions: c.practice_questions ?? 20,
		practiceMinutes: c.practice_minutes ?? 0,
		practicePassPercent: c.practice_pass_percent ?? 75,
		practiceRequiredOnly: !!c.practice_required_only,
	}),
}

const CERT_FIELDS = Object.keys(COURSE_SECTIONS.cert({}))
const PRACTICE_FIELDS = Object.keys(COURSE_SECTIONS.practice({}))

function normalizeExamDate(examDate) {
	if (typeof examDate !== 'string') return ''
	// "YYYY-MM-DDTHH:MM" (datetime-local) or legacy "YYYY-MM-DD"
	if (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(examDate)) return examDate
	if (/^\d{4}-\d{2}-\d{2}$/.test(examDate)) return examDate + 'T09:00'
	return ''
}

/**
 * The given form fields as one comparable string. Selections compare without their order. Of the
 * certificate layout only the part its Save sends counts; images and background store themselves.
 */
function fieldState(source, fields) {
	return JSON.stringify(fields.map((field) => {
		const value = source[field]
		if (field === 'certLayout') return certLayoutPayload(value)
		return Array.isArray(value) ? value.map(String).sort() : value
	}))
}

/**
 * Take over the server's values of one section, unless the form holds something else than
 * `expected` by now: then the person changed it and has not saved it yet, and it stays.
 *
 * @param {object} vm - the component
 * @param {string} section - section name
 * @param {object} fresh - form values from the server
 * @param {string} [expected] - fieldState() the form may be overwritten in; default: as last
 *   taken over from the server. A save passes the state it sent.
 */
function adoptServerValues(vm, section, fresh, expected = vm._serverState?.[section]) {
	const fields = Object.keys(fresh)
	if (expected === undefined || fieldState(vm, fields) === expected) {
		Object.assign(vm, fresh)
	}
	vm._serverState = { ...vm._serverState, [section]: fieldState(fresh, fields) }
	// what learners see now, whatever the unsaved switch says
	if (section === 'cert') vm.certEnabledSaved = fresh.certEnabled
}

// The campaigns recommended to learners (FEATURED_CAMPAIGN_IDS in AbenteuerMode). All of them have
// a playable graph; campaign files without one are never offered to learners.
const RECOMMENDED_CAMPAIGN_IDS = ['der_grosse_ausfall', 'phishing_friday', 'zero_day_rechenzentrum', 'ghostline_quest']

// GitHub #36: the competition modes, grouped as "Spielmodi" when gamification is off.
const GAME_MODE_KEYS = ['duel', 'gameshow', 'league', 'abenteuer']

export default {
	name: 'CourseTabVerwaltung',

	components: {
		CertLayoutSettings,
		NcButton,
		NcNoteCard,
		NcCheckboxRadioSwitch,
	},

	props: {
		// GitHub #35: CourseDetail's single instructor gate (membership, student view off).
		actsAsInstructor: { type: Boolean, default: false },
		// GitHub #36: the admin's global gamification switch (App.vue → CourseDetail). Default on.
		gamificationEnabled: { type: Boolean, default: true },
		courseId: {
			type: Number,
			required: true,
		},
		course: {
			type: Object,
			default: null,
		},
		coursePools: {
			type: Array,
			default: () => [],
		},
		userRole: {
			type: String,
			required: true,
		},
		activeTab: {
			type: String,
			default: '',
		},
	},

	emits: ['error', 'refresh-course-detail', 'tab-change'],
	data() {
		return {
			currentSubTab: 'mode-config',
			modeConfigLocal: {},
			// The mode config as the server last stored it. The sprint, Talk and tools saves send
			// this instead of modeConfigLocal, so switches changed elsewhere on the page without
			// pressing their own Save are not stored with them (GitHub #35).
			savedModeConfig: {},
			savingLinkedin: false,
			savingCredentialDownload: false,
			savingModeConfig: false,
			modeConfigSaved: false,
			adminEnabledTools: [...ALL_TOOL_IDS],
			toolConfigLocal: {},
			toolPickerOpen: false,
			loadingToolConfig: false,
			savingToolConfig: false,
			toolConfigSaved: false,
			leitnerSprint: false,
			talkRoomToken: '',
			savingTalkToken: false,
			talkTokenSaved: false,
			examDateLocal: '',
			savingExamDate: false,
			examDateSaved: false,
			availableCampaigns: [],
			selectedCampaignIds: [],
			loadingCampaignList: false,
			savingCampaigns: false,
			campaignsSaved: false,
			maintenanceMode: false,
			maintenanceModeSaved: false,
			scheduleItems: [],
			knownChapterRefs: [],
			loadingSchedule: false,
			scheduleLoadError: false,
			savingSchedule: false,
			scheduleSaved: false,
			deletingSchedule: false,
			certEnabled: false,
			certEnabledSaved: false,
			certPassPercent: 80,
			certRequiredPoolIds: [],
			// GitHub #75: {amount, unit} — days, months or years (stored as months)
			certValidity: { amount: 0, unit: 'days' },
			// GitHub #43: the certificate layout as Course::jsonSerialize gives it (cert_layout).
			certLayout: certLayoutFromServer(null),
			// GitHub #47: course default of the exam scope; '' = none.
			examScopeQuestions: '',
			examScopeMinutes: '',
			// GitHub #87: '' = unlimited
			examAttemptLimit: '',
			// Review after a graded exam: 'full' | 'wrong' | 'score'
			examReview: 'full',
			certSaving: false,
			certSaved: false,
			practiceEnabled: false,
			practiceQuestions: 20,
			practiceMinutes: 0,
			practicePassPercent: 75,
			practiceRequiredOnly: false,
			practiceSaving: false,
			practiceSaved: false,
		}
	},

	computed: {
		// GitHub #35: course membership minus the student view, computed once in CourseDetail.
		isInstructor() {
			return this.actsAsInstructor
		},
		visibleSubTabs() {
			return [
				{ id: 'mode-config', label: t('learning', 'Kursregeln') },
				{ id: 'schedule', label: t('learning', 'Zeitplan') },
			]
		},
		// GitHub #35: each switch says what it switches. The texts describe the current behaviour;
		// change them together with it.
		modeConfigKeys() {
			return [
				{ key: 'training', label: t('learning', 'Training'), description: t('learning', 'Üben mit Rückmeldung und Erklärung direkt nach jeder Antwort.') },
				{ key: 'leitner', label: t('learning', 'Leitner'), description: t('learning', 'Karteikasten mit fünf Fächern: Richtig beantwortete Karten rücken ein Fach weiter und kommen in immer größeren Abständen wieder, falsch beantwortete zurück ins erste Fach. Die Sprint-Einstellung erscheint nur, solange Leitner eingeschaltet ist.') },
				{ key: 'exam', label: t('learning', 'Prüfung'), description: t('learning', 'Prüfung über einen Pool, Rückmeldung erst am Ende. Bei aktiver Zertifizierung zählen nur Prüfungen, die hier im Kurs gestartet werden.') },
				{ key: 'duel', label: t('learning', 'Duell'), description: t('learning', 'Zwei Kursmitglieder beantworten dieselben Fragen gegeneinander (Bereich Arena).') },
				{ key: 'gameshow', label: t('learning', 'Gameshow'), description: t('learning', 'Quizrunde für mehrere Kursmitglieder gleichzeitig, in verschiedenen Spielformen (Bereich Arena).') },
				{ key: 'league', label: t('learning', 'Liga'), description: t('learning', 'Wertung der Kursmitglieder über eine ganze Saison statt über eine einzelne Runde.') },
				{ key: 'abenteuer', label: t('learning', 'Abenteuer'), description: t('learning', 'Story-Kampagnen, in denen die Fragen in eine Handlung eingebettet sind. Die Auswahl der Kampagnen erscheint nur, solange Abenteuer eingeschaltet ist.') },
				{ key: 'classbook', label: t('learning', 'Klassenbuch'), description: t('learning', 'Verzeichnis der Kursmitglieder im Bereich Teilnehmer: Lernende können ihr Profil im Kurs sichtbar machen, Hilfe anbieten und sich gegenseitig Kudos geben.') },
				{ key: 'buddies', label: t('learning', 'Lernpartner'), description: t('learning', 'Im Bereich Kommunikation sehen Lernende andere Kursmitglieder, die ihnen bei einem Thema helfen können oder bei einem Thema Hilfe suchen, das sie selbst beherrschen. Grundlage sind die Hilfe-Themen, die beide in ihrem Lernprofil eingetragen haben.') },
				{
					key: 'course_summary',
					label: t('learning', 'Abschluss-Tab'),
					// GitHub #36: without gamification the overview has no XP and no badges
					description: this.gamificationEnabled
						? t('learning', 'Gibt den Lernenden ihre Abschluss-Übersicht frei (Beherrschung, XP, Abzeichen). Bei aktiver Zertifizierung sehen sie den Abschluss-Tab mit ihrem Zertifikat auch ohne diesen Schalter.')
						: t('learning', 'Gibt den Lernenden ihre Abschluss-Übersicht frei (Sessions, Genauigkeit, Problemstellen). Bei aktiver Zertifizierung sehen sie den Abschluss-Tab mit ihrem Zertifikat auch ohne diesen Schalter.'),
				},
			]
		},
		// GitHub #36: with gamification off duel, gameshow, league and adventure are "Spielmodi" in
		// a collapsed area of their own. With gamification on the list is the same as before.
		primaryModeKeys() {
			if (this.gamificationEnabled) return this.modeConfigKeys
			return this.modeConfigKeys.filter((mode) => !GAME_MODE_KEYS.includes(mode.key))
		},
		gameModeKeys() {
			if (this.gamificationEnabled) return []
			return this.modeConfigKeys.filter((mode) => GAME_MODE_KEYS.includes(mode.key))
		},
		activeGameModeCount() {
			return this.gameModeKeys.filter((mode) => this.modeConfigLocal[mode.key] !== false).length
		},
		// Gate the settings that belong to a mode on the switch as the instructor sees it now.
		leitnerModeOn() {
			return this.modeConfigLocal.leitner !== false
		},
		abenteuerModeOn() {
			return this.modeConfigLocal.abenteuer === true
		},
		// A stored list without any playable campaign (also an empty one) shows learners nothing,
		// while no tick in the list below would mean "all".
		noStoredCampaignPlayable() {
			const allowed = this.course?.allowed_campaigns
			return this.availableCampaigns.length > 0
				&& Array.isArray(allowed)
				&& this.playableCampaignIds(allowed).length === 0
		},
		toolsSwitchedOn() {
			return this.modeConfigLocal.tools !== false
		},
		activeToolCount() {
			return this.toolConfigKeys.filter(({ key }) => this.isAdminToolEnabled(key) && this.toolConfigLocal[key] !== false).length
		},
		showToolSave() {
			// A closed list can still have a draft. With the master off only that switch is saved.
			if (this.savingToolConfig || this.toolsSwitchedOn !== (this.savedModeConfig.tools !== false)) return true
			return this.toolsSwitchedOn && (this.toolPickerOpen
				|| (!this.loadingToolConfig && fieldState(this, ['toolConfigLocal']) !== this._serverState?.tools))
		},
		linkedinOn() {
			return this.savedModeConfig?.linkedin !== false
		},
		credentialDownloadOn() {
			return this.savedModeConfig?.credential_download !== false
		},
		// CoursePool serialises `required` as an integer (0/1), hence the Number().
		// GitHub #35: judged on the stored mode config, which is what learners get — an unsaved
		// switch above changes nothing for them yet.
		certRequiredPoolNames() {
			return (this.coursePools || [])
				.filter((pool) => this.certRequiredPoolIds.includes(Number(pool.pool_id)))
				.map((pool) => pool.pool_name)
				.filter(Boolean)
		},
		certWithoutExamMode() {
			return this.certEnabled && this.savedModeConfig?.exam === false
		},
		hasRequiredPools() {
			return (this.coursePools || []).some((pool) => Number(pool.required) === 1 || pool.required === true)
		},
		toolConfigKeys() {
			return TOOL_CATALOG.map((tool) => ({
				key: tool.id,
				label: t('learning', tool.labelKey),
			}))
		},
	},

	watch: {
		activeTab: {
			immediate: true,
			handler(tab) {
				this.syncFromActiveTab(tab)
			},
		},
		course: {
			immediate: true,
			handler(c) {
				if (!c) {
					return
				}
				// Another course starts from scratch. The same course again (reloaded after a save)
				// only replaces what has no unsaved change.
				if (c.id !== this._formCourseId) {
					this._formCourseId = c.id
					this.toolPickerOpen = false
					this._serverState = {}
					this.savedModeConfig = {}
					this.modeConfigLocal = {}
				}
				for (const [section, valuesOf] of Object.entries(COURSE_SECTIONS)) {
					adoptServerValues(this, section, valuesOf(c))
				}
				this.adoptModeConfig(c.mode_config)
				if (this.availableCampaigns.length > 0) {
					adoptServerValues(this, 'campaigns', { selectedCampaignIds: this.playableCampaignIds(c.allowed_campaigns) })
				}
			},
		},
	},

	methods: {
		moveTablistFocus,
		t,

		jumpToRule(event) {
			const target = this.$el.querySelector(event.currentTarget.hash)
			if (!target) return
			if (target.id === 'rule-tools' && this.$refs.toolPicker) this.$refs.toolPicker.open = true
			target.focus({ preventScroll: true })
			target.scrollIntoView({ block: 'start' })
		},

		defaultSubTab() {
			return 'mode-config'
		},

		syncFromActiveTab(tab) {
			const validIds = this.visibleSubTabs.map((s) => s.id)
			if (validIds.includes(tab)) {
				this.currentSubTab = tab
			} else {
				this.currentSubTab = this.defaultSubTab()
			}
			this.lazyLoad(this.currentSubTab)
		},

		selectSubTab(tabId) {
			this.currentSubTab = tabId
			this.$emit('tab-change', tabId)
			this.lazyLoad(tabId)
		},

		lazyLoad(tab) {
			if (tab === 'mode-config') {
				this.modeConfigSaved = false
				this.loadToolSettings()
				this.loadCampaignList()
			}
			if (tab === 'schedule') {
				this.loadSchedule()
			}
		},

		normalizeModeConfig(modeConfig = {}) {
			return Object.assign({
				training: true,
				leitner: true,
				exam: true,
				duel: true,
				gameshow: true,
				league: true,
				abenteuer: false,
				course_summary: false,
				tools: true,
				classbook: true,
				buddies: true,
				linkedin: true,
				credential_download: true,
			}, modeConfig || {})
		},

		/**
		 * The stored mode switches as the new base; a switch changed here without saving stays.
		 *
		 * @param {object} modeConfig - mode_config from the server
		 * @param {object} [expected] - switches as last stored; a save passes what it sent
		 */
		adoptModeConfig(modeConfig, expected = this.savedModeConfig) {
			const stored = this.normalizeModeConfig(modeConfig)
			const local = { ...this.modeConfigLocal }
			for (const key of Object.keys(stored)) {
				if (local[key] === expected[key]) {
					local[key] = stored[key]
				}
			}
			this.modeConfigLocal = local
			this.savedModeConfig = stored
		},

		toggleMode(key, value) {
			this.modeConfigLocal[key] = value
		},

		async saveModeConfig() {
			this.$emit('error', '') // GitHub #72: a new attempt voids the last message
			this.savingModeConfig = true
			try {
				const sent = { ...this.modeConfigLocal }
				const res = await axios.put(generateUrl(`/apps/learning/api/courses/${this.courseId}/mode-config`), {
					modeConfig: sent,
				})
				this.adoptModeConfig(res.data?.mode_config || sent, sent)
				this.modeConfigSaved = true
				setTimeout(() => { this.modeConfigSaved = false }, 3000)
				this.$emit('refresh-course-detail')
			} catch (e) {
				console.error('Failed to save mode config', e)
				this.$emit('error', t('learning', 'Failed to save mode config'))
			} finally {
				this.savingModeConfig = false
			}
		},

		normalizeToolSelection(enabledTools = null, adminEnabledTools = this.adminEnabledTools) {
			const adminSource = Array.isArray(adminEnabledTools) ? adminEnabledTools : ALL_TOOL_IDS
			const effectiveTools = Array.isArray(enabledTools) ? enabledTools : adminSource
			return this.toolConfigKeys.reduce((acc, tool) => {
				acc[tool.key] = adminSource.includes(tool.key) && effectiveTools.includes(tool.key)
				return acc
			}, {})
		},

		isAdminToolEnabled(toolId) {
			return this.adminEnabledTools.includes(toolId)
		},

		toggleCourseTool(key, value) {
			if (!this.isAdminToolEnabled(key)) return
			this.toolConfigLocal[key] = value
		},

		async loadToolSettings() {
			this.loadingToolConfig = true
			try {
				const [adminResponse, courseResponse] = await Promise.all([
					axios.get(generateUrl('/apps/learning/api/settings/tools')),
					axios.get(generateUrl(`/apps/learning/api/courses/${this.courseId}/tools`)),
				])
				this.adminEnabledTools = ALL_TOOL_IDS.filter((toolId) =>
					(adminResponse.data?.enabled_tools || ALL_TOOL_IDS).includes(toolId),
				)
				const enabledTools = courseResponse.data?.enabled_tools ?? null
				adoptServerValues(this, 'tools', { toolConfigLocal: this.normalizeToolSelection(enabledTools, this.adminEnabledTools) })
				this.toolConfigSaved = false
			} catch (e) {
				this.adminEnabledTools = [...ALL_TOOL_IDS]
				this.toolConfigLocal = this.normalizeToolSelection(this.course?.enabled_tools ?? null, this.adminEnabledTools)
			} finally {
				this.loadingToolConfig = false
			}
		},

		async saveToolConfig() {
			this.$emit('error', '') // GitHub #72: a new attempt voids the last message
			this.savingToolConfig = true
			try {
				// GitHub #35: the master switch lives in mode_config. Saved on the last saved mode
				// config, so pressing "Save tools" does not also save mode switches the instructor
				// changed above without saving them.
				const toolsOn = this.toolsSwitchedOn
				const sent = { ...this.normalizeModeConfig(this.savedModeConfig), tools: toolsOn }
				const modeRes = await axios.put(generateUrl(`/apps/learning/api/courses/${this.courseId}/mode-config`), {
					modeConfig: sent,
				})
				this.savedModeConfig = this.normalizeModeConfig(modeRes.data?.mode_config || sent)
				this.modeConfigLocal.tools = this.savedModeConfig.tools !== false
				if (!toolsOn) {
					// The hidden per-tool selection stays as it was stored.
					this.toolConfigSaved = true
					this.$emit('refresh-course-detail')
					setTimeout(() => { this.toolConfigSaved = false }, 3000)
					return
				}
				const sentTools = fieldState(this, ['toolConfigLocal'])
				const selectedTools = this.toolConfigKeys
					.map((tool) => tool.key)
					.filter((toolId) => this.isAdminToolEnabled(toolId) && this.toolConfigLocal[toolId] !== false)
				const normalizedAdminTools = ALL_TOOL_IDS.filter((toolId) => this.adminEnabledTools.includes(toolId))
				const payloadEnabledTools = JSON.stringify(selectedTools) === JSON.stringify(normalizedAdminTools)
					? null
					: selectedTools
				const res = await axios.put(generateUrl(`/apps/learning/api/courses/${this.courseId}/tools`), {
					enabledTools: payloadEnabledTools,
				})
				const savedTools = res.data?.enabled_tools ?? payloadEnabledTools
				adoptServerValues(this, 'tools', { toolConfigLocal: this.normalizeToolSelection(savedTools, this.adminEnabledTools) }, sentTools)
				this.toolConfigSaved = true
				// The learning space renders from the course detail; without a refresh it kept
				// showing the previous selection until the page was reloaded.
				this.$emit('refresh-course-detail')
				setTimeout(() => { this.toolConfigSaved = false }, 3000)
			} catch (e) {
				console.error('Failed to save tool config', e)
				this.$emit('error', t('learning', 'Failed to save tool config'))
			} finally {
				this.savingToolConfig = false
			}
		},

		async saveMaintenanceMode() {
			this.$emit('error', '') // GitHub #72: a new attempt voids the last message
			const enabled = this.maintenanceMode
			try {
				await axios.patch(
					generateUrl(`/apps/learning/api/courses/${this.courseId}/maintenance`),
					{ enabled },
				)
				adoptServerValues(this, 'maintenance', { maintenanceMode: enabled })
				this.maintenanceModeSaved = true
				setTimeout(() => { this.maintenanceModeSaved = false }, 3000)
				this.$emit('refresh-course-detail')
			} catch (e) {
				console.error('Failed to save maintenance mode', e)
				// The checkbox flipped before the request; put it back to the stored state.
				this.maintenanceMode = !enabled
				this.$emit('error', t('learning', 'Failed to save maintenance mode'))
			}
		},

		// GitHub #67: only the LinkedIn switch is saved here; the mode switches go as last stored,
		// so unsaved changes above are not saved along with it.
		async saveLinkedin(value, input = null) {
			this.$emit('error', '') // GitHub #72: a new attempt voids the last message
			this.savingLinkedin = true
			const sent = { ...this.normalizeModeConfig(this.savedModeConfig), linkedin: value }
			try {
				const res = await axios.put(generateUrl(`/apps/learning/api/courses/${this.courseId}/mode-config`), {
					modeConfig: sent,
				})
				this.savedModeConfig = this.normalizeModeConfig(res.data?.mode_config || sent)
				this.modeConfigLocal.linkedin = this.savedModeConfig.linkedin
				this.$emit('refresh-course-detail')
			} catch (e) {
				// The checkbox flipped before the request; put it back to the stored state.
				if (input) input.checked = this.linkedinOn
				this.$emit('error', t('learning', 'Failed to save mode config'))
			} finally {
				this.savingLinkedin = false
			}
		},

		// GitHub #95: only the credential switch is saved here, on the last stored mode config (like
		// LinkedIn). modeConfigLocal follows, so a later Save of the mode switches above, which
		// sends modeConfigLocal, does not turn it back.
		async saveCredentialDownload(value, input = null) {
			this.$emit('error', '') // GitHub #72: a new attempt voids the last message
			this.savingCredentialDownload = true
			const sent = { ...this.normalizeModeConfig(this.savedModeConfig), credential_download: value }
			try {
				const res = await axios.put(generateUrl(`/apps/learning/api/courses/${this.courseId}/mode-config`), {
					modeConfig: sent,
				})
				this.savedModeConfig = this.normalizeModeConfig(res.data?.mode_config || sent)
				this.modeConfigLocal.credential_download = this.savedModeConfig.credential_download
				this.$emit('refresh-course-detail')
			} catch (e) {
				// The checkbox flipped before the request; put it back to the stored state.
				if (input) input.checked = this.credentialDownloadOn
				this.$emit('error', t('learning', 'Failed to save mode config'))
			} finally {
				this.savingCredentialDownload = false
			}
		},

		async saveLeitnerSprint() {
			this.$emit('error', '') // GitHub #72: a new attempt voids the last message
			const leitnerSprint = this.leitnerSprint
			try {
				// Only the sprint flag is saved here; the mode switches go as last stored.
				const sent = this.normalizeModeConfig(this.savedModeConfig)
				const res = await axios.put(generateUrl(`/apps/learning/api/courses/${this.courseId}/mode-config`), {
					modeConfig: sent,
					leitnerSprint,
				})
				adoptServerValues(this, 'sprint', { leitnerSprint })
				this.savedModeConfig = this.normalizeModeConfig(res.data?.mode_config || sent)
				this.$emit('refresh-course-detail')
			} catch (e) {
				// The checkbox flipped before the request; put it back and say so (audit #180).
				this.leitnerSprint = !leitnerSprint
				this.$emit('error', t('learning', 'Failed to save mode config'))
			}
		},

		async saveTalkRoomToken() {
			this.$emit('error', '') // GitHub #72: a new attempt voids the last message
			this.savingTalkToken = true
			const talkRoomToken = this.talkRoomToken
			const typed = fieldState(this, ['talkRoomToken'])
			try {
				// Only the Talk token is saved here; the mode switches go as last stored.
				const sent = this.normalizeModeConfig(this.savedModeConfig)
				const res = await axios.put(generateUrl(`/apps/learning/api/courses/${this.courseId}/mode-config`), {
					modeConfig: sent,
					talkRoomToken,
				})
				adoptServerValues(this, 'talk', { talkRoomToken }, typed)
				this.savedModeConfig = this.normalizeModeConfig(res.data?.mode_config || sent)
				this.$emit('refresh-course-detail')
				this.talkTokenSaved = true
				setTimeout(() => { this.talkTokenSaved = false }, 3000)
			} catch (e) {
				// An invalid token is a 400 the user can fix; it used to fail without a word (audit #180).
				this.$emit('error', e?.response?.data?.error === 'Invalid talk room token format'
					? t('learning', 'Ungültiges Talk-Token: Nur Buchstaben und Ziffern sind erlaubt.')
					: t('learning', 'Talk-Token konnte nicht gespeichert werden.'))
			} finally {
				this.savingTalkToken = false
			}
		},

		async saveExamDate() {
			this.$emit('error', '') // GitHub #72: a new attempt voids the last message
			this.savingExamDate = true
			try {
				const sent = fieldState(this, ['examDateLocal'])
				const payloadExamDate = this.examDateLocal || null
				const res = await axios.patch(generateUrl(`/apps/learning/api/courses/${this.courseId}/exam-date`), {
					examDate: payloadExamDate,
				})
				adoptServerValues(this, 'examDate', { examDateLocal: normalizeExamDate(res.data?.exam_date) }, sent)
				this.examDateSaved = true
				setTimeout(() => { this.examDateSaved = false }, 3000)
				this.$emit('refresh-course-detail')
			} catch (e) {
				console.error('Failed to save exam date', e)
				this.$emit('error', t('learning', 'Failed to save exam date'))
			} finally {
				this.savingExamDate = false
			}
		},

		async clearExamDate() {
			this.examDateLocal = ''
			await this.saveExamDate()
		},

		async loadCampaignList() {
			this.loadingCampaignList = true
			try {
				const res = await axios.get(generateUrl('/apps/learning/api/story/campaigns'))
				const raw = res.data.campaigns || res.data || []
				// Learners can only start graph campaigns (AbenteuerMode leaves the others out).
				this.availableCampaigns = (Array.isArray(raw) ? raw : []).filter((c) => c.graph_mode)
				// Init selection from course data; a stored campaign that is not playable is left
				// out, so the next save drops it.
				adoptServerValues(this, 'campaigns', { selectedCampaignIds: this.playableCampaignIds(this.course?.allowed_campaigns) })
			} catch (e) {
				this.availableCampaigns = []
			} finally {
				this.loadingCampaignList = false
			}
		},

		/** The ids of a stored campaign list that are playable; none for "no list" (= all). */
		playableCampaignIds(ids) {
			const stored = Array.isArray(ids) ? ids : []
			return this.availableCampaigns.map((c) => c.campaign_id).filter((id) => stored.includes(id))
		},

		toggleCampaign(campaignId, checked) {
			if (checked) {
				if (!this.selectedCampaignIds.includes(campaignId)) {
					this.selectedCampaignIds.push(campaignId)
				}
			} else {
				this.selectedCampaignIds = this.selectedCampaignIds.filter((id) => id !== campaignId)
			}
		},

		selectAllCampaigns() {
			this.selectedCampaignIds = this.availableCampaigns.map((c) => c.campaign_id)
		},

		selectRecommendedCampaigns() {
			this.selectedCampaignIds = this.playableCampaignIds(RECOMMENDED_CAMPAIGN_IDS)
		},

		clearCampaignSelection() {
			this.selectedCampaignIds = []
		},

		async saveCampaignSelection() {
			this.$emit('error', '') // GitHub #72: a new attempt voids the last message
			this.savingCampaigns = true
			const selectedCampaignIds = [...this.selectedCampaignIds]
			const sent = fieldState(this, ['selectedCampaignIds'])
			try {
				const payload = selectedCampaignIds.length > 0
					? { campaignIds: selectedCampaignIds }
					: { campaignIds: null }
				await axios.patch(
					generateUrl(`/apps/learning/api/courses/${this.courseId}/campaign-selection`),
					payload,
				)
				adoptServerValues(this, 'campaigns', { selectedCampaignIds }, sent)
				this.campaignsSaved = true
				setTimeout(() => { this.campaignsSaved = false }, 3000)
				this.$emit('refresh-course-detail')
			} catch (e) {
				console.error('Failed to save campaign selection', e)
				this.$emit('error', t('learning', 'Failed to save campaign selection'))
			} finally {
				this.savingCampaigns = false
			}
		},


		async loadSchedule() {
			this.loadingSchedule = true
			this.scheduleLoadError = false
			try {
				const res = await axios.get(generateUrl(`/apps/learning/api/courses/${this.courseId}/schedule`))
				const items = res.data?.schedule || []
				this.scheduleItems = items.map((item) => ({ ...item }))
				this.knownChapterRefs = Array.isArray(res.data?.known_chapter_refs) ? res.data.known_chapter_refs : []
			} catch (e) {
				// An empty editor here looked like "no schedule yet"; a row added and saved then
				// replaced the whole stored schedule.
				console.error('Failed to load schedule', e)
				this.scheduleItems = []
				this.knownChapterRefs = []
				this.scheduleLoadError = true
			} finally {
				this.loadingSchedule = false
			}
		},

		addScheduleRow() {
			const nextOrder = this.scheduleItems.length + 1
			this.scheduleItems.push({
				chapter_ref: '',
				chapter_title: '',
				start_date: '',
				target_date: '',
				sort_order: nextOrder,
			})
		},

		removeScheduleRow(idx) {
			this.scheduleItems.splice(idx, 1)
			this.scheduleItems.forEach((item, i) => {
				item.sort_order = i + 1
			})
		},

		async saveSchedule() {
			this.$emit('error', '') // GitHub #72: a new attempt voids the last message
			if (this.scheduleLoadError) {
				return
			}
			this.savingSchedule = true
			this.scheduleSaved = false
			try {
				const payload = buildSchedulePayload(this.scheduleItems)
				const duplicate = firstDuplicateChapterRef(payload)
				if (duplicate !== null) {
					this.$emit('error', t('learning', 'Die Kapitel-Kennung „{ref}“ kommt mehrfach vor. Jede Zeile braucht eine eigene Kennung.', { ref: duplicate }))
					return
				}
				const res = await axios.put(
					generateUrl(`/apps/learning/api/courses/${this.courseId}/schedule`),
					// CourseController::setSchedule() takes `entries`. Sending `schedule` left it at
					// its [] default, which ScheduleService reads as "replace with nothing": it
					// deleted every row and inserted none, then answered 200 so the UI said "saved".
					{ entries: payload },
				)
				const saved = res.data?.schedule || payload
				this.scheduleItems = saved.map((item) => ({ ...item }))
				this.scheduleSaved = true
				setTimeout(() => { this.scheduleSaved = false }, 3000)
			} catch (e) {
				console.error('Failed to save schedule', e)
				// A 400 carries ScheduleService's reason (which row, which field); without it the
				// instructor could not tell what to change.
				const reason = e?.response?.status === 400 ? e.response.data?.error : ''
				this.$emit('error', reason
					? `${t('learning', 'Failed to save schedule')}: ${reason}`
					: t('learning', 'Failed to save schedule'))
			} finally {
				this.savingSchedule = false
			}
		},

		async deleteSchedule() {
			this.$emit('error', '') // GitHub #72: a new attempt voids the last message
			this.deletingSchedule = true
			try {
				await axios.delete(generateUrl(`/apps/learning/api/courses/${this.courseId}/schedule`))
				this.scheduleItems = []
			} catch (e) {
				console.error('Failed to delete schedule', e)
				this.$emit('error', t('learning', 'Failed to delete schedule'))
			} finally {
				this.deletingSchedule = false
			}
		},

		toggleCertPool(poolId, checked) {
			const id = Number(poolId)
			if (checked) {
				if (!this.certRequiredPoolIds.includes(id)) {
					this.certRequiredPoolIds.push(id)
				}
			} else {
				this.certRequiredPoolIds = this.certRequiredPoolIds.filter((p) => p !== id)
			}
		},

		/**
		 * GitHub #47: '' = no course default, sent as 0. Anything else must be a whole number in
		 * range; returns null for an invalid value.
		 */
		parseExamScopeDefault(raw, max) {
			const text = String(raw ?? '').trim()
			if (text === '') {
				return 0
			}
			const value = Number(text)
			return Number.isInteger(value) && value >= 1 && value <= max ? value : null
		},
		async saveCertConfig() {
			this.$emit('error', '') // GitHub #72: a new attempt voids the last message
			const examQuestions = this.parseExamScopeDefault(this.examScopeQuestions, 500)
			const examMinutes = this.parseExamScopeDefault(this.examScopeMinutes, 600)
			if (examQuestions === null) {
				this.$emit('error', t('learning', 'Fragen pro Prüfung: eine ganze Zahl von 1 bis {max}.', { max: 500 }))
				return
			}
			if (examMinutes === null) {
				this.$emit('error', t('learning', 'Zeitlimit: eine ganze Zahl von 1 bis 600 Minuten.'))
				return
			}
			const examAttemptLimit = this.parseExamScopeDefault(this.examAttemptLimit, 50)
			if (examAttemptLimit === null) {
				this.$emit('error', t('learning', 'Prüfungsversuche: eine ganze Zahl von 1 bis 50, oder leer für unbegrenzt.'))
				return
			}
			this.certSaving = true
			this.certSaved = false
			const sent = fieldState(this, CERT_FIELDS)
			try {
				const result = await updateCertConfig(this.courseId, {
					certEnabled: this.certEnabled,
					certPassPercent: this.certPassPercent,
					certRequiredPoolIds: this.certRequiredPoolIds,
					...validityPayload(this.certValidity),
					examQuestions,
					examMinutes,
					// GitHub #87: only sent with certification on (the field is hidden otherwise)
					...(this.certEnabled ? { examAttemptLimit } : {}),
					examReview: this.examReview,
					certLayout: certLayoutPayload(this.certLayout),
				})
				// Server response is camelCase (CourseController::updateCertConfig)
				adoptServerValues(this, 'cert', {
					certEnabled: result.certEnabled ?? false,
					certPassPercent: result.certPassPercent ?? 80,
					certRequiredPoolIds: Array.isArray(result.certRequiredPoolIds)
						? result.certRequiredPoolIds.map((id) => Number(id))
						: [],
					certValidity: validityFromCourse(result.certValidityDays, result.certValidityMonths),
					certLayout: result.certLayout ? certLayoutFromServer(result.certLayout) : this.certLayout,
					examScopeQuestions: result.examQuestions ? String(result.examQuestions) : '',
					examScopeMinutes: result.examMinutes ? String(result.examMinutes) : '',
					examAttemptLimit: result.examAttemptLimit ? String(result.examAttemptLimit) : '',
					examReview: result.examReview || 'full',
				}, sent)
				this.certSaved = true
				setTimeout(() => { this.certSaved = false }, 3000)
				this.$emit('refresh-course-detail')
			} catch (e) {
				console.error('saveCertConfig failed', e)
				this.$emit('error', t('learning', 'Failed to save cert config'))
			} finally {
				this.certSaving = false
			}
		},
		async savePracticeConfig() {
			this.$emit('error', '') // GitHub #72: a new attempt voids the last message
			this.practiceSaving = true
			this.practiceSaved = false
			const sent = fieldState(this, PRACTICE_FIELDS)
			try {
				const result = await updatePracticeConfig(this.courseId, {
					practiceEnabled: this.practiceEnabled,
					practiceQuestions: this.practiceQuestions,
					practiceMinutes: this.practiceMinutes,
					practicePassPercent: this.practicePassPercent,
					practiceRequiredOnly: this.practiceRequiredOnly,
				})
				adoptServerValues(this, 'practice', COURSE_SECTIONS.practice(result), sent)
				this.practiceSaved = true
				setTimeout(() => { this.practiceSaved = false }, 3000)
				this.$emit('refresh-course-detail')
			} catch (e) {
				console.error('savePracticeConfig failed', e)
				this.$emit('error', t('learning', 'Probeprüfung konnte nicht gespeichert werden.'))
			} finally {
				this.practiceSaving = false
			}
		},
	},
}
</script>

<style scoped>
.course-tab-verwaltung { padding: 0; }

/* Sub-nav pills */
.verwaltung-subnav {
	display: flex;
	gap: 6px;
	padding: 8px 0 16px;
	flex-wrap: wrap;
}
.verwaltung-pill {
	padding: 6px 16px;
	border-radius: 20px;
	border: 1px solid var(--color-border);
	background: var(--color-main-background);
	color: var(--color-text-maxcontrast);
	cursor: pointer;
	font-size: 0.9em;
	font-weight: 600;
	transition: background 0.15s, border-color 0.15s;
}
.verwaltung-pill:hover { background: var(--color-background-hover); }
/* same as the sub-tabs of the other course areas: filled is the level above */
.verwaltung-pill.active {
	background: color-mix(in srgb, var(--color-primary-element) 12%, transparent);
	color: var(--color-primary-element);
	border-color: var(--color-primary-element);
	font-weight: 600;
}

/* Mode Config */
.mode-config-section { padding: 16px 0; overflow-wrap: anywhere; }
.rule-jumps { display: flex; flex-wrap: wrap; gap: 4px 16px; margin-block-end: 16px; }
.rule-jumps a { padding-block: 4px; color: var(--color-main-text); text-decoration: underline; text-underline-offset: 3px; }
.mode-config-section [tabindex="-1"] { scroll-margin-block-start: 16px; }
.rule-jumps a:focus-visible, .mode-config-section [tabindex="-1"]:focus-visible {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
}
.mode-config-hint { color: var(--color-text-maxcontrast); margin-bottom: 16px; font-size: 0.9em; }
.mode-toggles { display: flex; flex-direction: column; gap: 12px; margin-bottom: 20px; }
.mode-toggle-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
.mode-toggle-row--described { flex-direction: column; align-items: flex-start; gap: 2px; }
.mode-description { padding-inline-start: 28px; line-height: 1.4; }
.mode-description__state { color: var(--color-main-text); }
.tools-master-toggle { margin-bottom: 8px; }
.mode-toggle-label { display: flex; align-items: center; gap: 10px; cursor: pointer; font-size: 1em; }
.mode-toggle-label input[type="checkbox"] { width: 18px; height: 18px; cursor: pointer; }
.mode-toggle-label input[type="checkbox"]:disabled { opacity: 0.5; cursor: not-allowed; }
.mode-config-saved { margin-top: 12px; }
.game-modes { margin: -8px 0 20px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large, 8px); padding: 8px 12px; }
/* list-item keeps the native disclosure triangle (it mirrors in RTL by itself); flex would drop it */
.game-modes__summary { display: list-item; cursor: pointer; font-weight: 600; }
.game-modes__heading { display: inline-flex; flex-wrap: wrap; max-inline-size: calc(100% - 1.5em); align-items: center; gap: 4px 8px; }
.tool-picker[open] > summary { margin-block-end: 12px; }
.tool-picker .mode-toggle-row { flex-wrap: wrap; }
.game-modes__count { color: var(--color-text-maxcontrast); font-weight: 400; font-size: 0.9em; }
.game-modes__list { margin: 12px 0 4px; }
.game-modes__active {
	margin-inline-start: 4px;
	padding: 0 8px;
	border-radius: 10px;
	font-size: 0.8em;
	background: var(--color-primary-element-light, var(--color-background-dark));
	color: var(--color-primary-element-light-text, var(--color-main-text));
}
.mode-config-note { color: var(--color-text-maxcontrast); font-size: 0.85em; }
.tool-config-section { margin-top: 28px; padding-top: 20px; border-top: 1px solid var(--color-border); }
.tool-config-section h3 { margin: 0 0 8px; }
.exam-date-row { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-top: 8px; }
.exam-date-input {
	padding: 6px 10px;
	border: 1px solid var(--color-border-maxcontrast);
	border-radius: var(--border-radius);
	font-size: 0.95em;
	max-width: 100%;
}

/* Talk token input */
.talk-token-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 8px; }
.talk-token-input {
	padding: 6px 10px;
	border: 1px solid var(--color-border-maxcontrast);
	border-radius: var(--border-radius);
	font-size: 0.95em;
	width: 280px;
	max-width: 100%;
	min-width: 0;
}
/* A Save button keeps its full label; the row wraps instead of squeezing it to "Sp…". */
.talk-token-row > .button-vue,
.exam-date-row > .button-vue { flex-shrink: 0; }
.campaign-quick-actions {
	display: flex;
	gap: 8px;
	flex-wrap: wrap;
	margin-bottom: 12px;
}

/* Cert config (Phase 154) */
.cert-config-field { margin: 14px 0; display: flex; flex-direction: column; gap: 6px; }
.cert-config-field > label { font-weight: 600; font-size: 0.9em; }
/* GitHub #75: amount and unit of the certificate validity side by side */
.cert-validity-row {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.cert-validity-amount {
	inline-size: 8em;
}

.cert-config-input {
	padding: 6px 10px;
	border: 1px solid var(--color-border-maxcontrast);
	border-radius: var(--border-radius);
	background: var(--color-main-background);
	color: var(--color-main-text);
	font-size: 0.95em;
	width: 160px;
	max-width: 100%;
}

/* The review options are sentences: the closed select must show the chosen one in full,
   without stretching across the whole settings column. */
.cert-config-input.exam-review-select {
	width: auto;
	min-width: 160px;
	max-width: min(480px, 100%);
}

/* The exam scope placeholders ("By number of questions" and its translations) must fit. */
.cert-config-input.exam-scope-input {
	width: 18em;
}

/* Schedule */
.schedule-section { padding: 16px 0; }

.schedule-table {
	width: 100%;
	border-collapse: collapse;
	margin-bottom: 16px;
}

.schedule-table th {
	text-align: left;
	font-size: 0.85em;
	font-weight: 600;
	color: var(--color-text-maxcontrast);
	padding: 8px 8px 8px 0;
	border-bottom: 1px solid var(--color-border);
}

.schedule-table td {
	padding: 6px 8px 6px 0;
	vertical-align: middle;
}

.schedule-input {
	padding: 6px 10px;
	border: 1px solid var(--color-border-maxcontrast);
	border-radius: var(--border-radius);
	background: var(--color-main-background);
	color: var(--color-main-text);
	font-size: 0.9em;
	width: 100%;
	max-width: 100%;
}

.schedule-input--title {
	min-width: 180px;
}

.schedule-input--ref {
	min-width: 140px;
}

.schedule-remove-btn {
	background: none;
	border: none;
	font-size: 1.3em;
	color: var(--color-error-text);
	cursor: pointer;
	padding: 4px 8px;
	border-radius: var(--border-radius);
	transition: background 0.15s;
}

.schedule-remove-btn:hover {
	background: color-mix(in srgb, var(--color-error) 10%, transparent);
}

.schedule-actions {
	display: flex;
	gap: 8px;
	flex-wrap: wrap;
}

.schedule-load-error {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 8px;
}
</style>
