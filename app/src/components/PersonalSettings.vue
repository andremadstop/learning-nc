<template>
  <div class="learning-settings-wrap">
    <!-- GitHub #57: only while the assistant is on, and it leads to the picker. NcNoteCard has no
         action props (show-action/action-text were ignored), so the buttons live in its slot. -->
    <NcNoteCard v-if="showSkinPickerHint" type="info" class="skin-picker-hint">
      <p>{{ t('learning', 'Neu: VirtuProf kann dich auch als anderer Charakter begleiten. Du wählst ihn unten unter „Charakter-Auswahl“.') }}</p>
      <div class="skin-picker-hint__actions">
        <NcButton variant="secondary" class="skin-picker-hint__go" @click="goToSkinPicker">
          {{ t('learning', 'Zur Charakter-Auswahl') }}
        </NcButton>
        <NcButton variant="tertiary" class="skin-picker-hint__close" @click="closeSkinPickerHint">
          {{ t('learning', 'Hinweis schließen') }}
        </NcButton>
      </div>
    </NcNoteCard>

    <h2>{{ t('learning', 'Personal Settings') }}</h2>

    <div v-if="loading" class="loading">
      <NcLoadingIcon :size="32" />
      <span>{{ t('learning', 'Loading...') }}</span>
    </div>

    <div v-else class="settings-form">
      <!-- GitHub #56: the label is the switch's own slot (Nextcloud pattern: switch and label on one
           line, and the switch gets an accessible name); help text is its description. -->
      <div v-if="userRole === 'instructor'" class="switch-row student-view-override">
        <NcCheckboxRadioSwitch
          :model-value="studentViewOverride"
          type="switch"
          :description="t('learning', 'Display the learner-facing tabs (Today, Pools, Skill-Map) even though you are an instructor or admin. Useful for previewing what students see.')"
          @update:model-value="$emit('student-view-override-changed', !!$event)">
          {{ t('learning', 'Show student view') }}
        </NcCheckboxRadioSwitch>
      </div>

      <!-- GitHub #36/#58: the daily challenge only exists with gamification on (StudentDashboard). -->
      <div v-if="gamificationEnabled" class="switch-row">
        <NcCheckboxRadioSwitch
          :model-value="form.dailyChallengeEnabled"
          type="switch"
          @update:model-value="form.dailyChallengeEnabled = !!$event">
          {{ t('learning', 'Daily Challenge enabled') }}
        </NcCheckboxRadioSwitch>
      </div>

      <div class="field-row">
        <label for="content-language">{{ t('learning', 'Content Language') }}</label>
        <select id="content-language" v-model="form.contentLanguage" class="nc-input">
          <option value="">{{ t('learning', 'Original content') }}</option>
          <option v-for="language in contentLanguageOptions" :key="language.key" :value="language.key">
            {{ language.label }}
          </option>
        </select>
      </div>

      <div class="switch-row">
        <NcCheckboxRadioSwitch
          :model-value="form.notificationsEnabled"
          type="switch"
          @update:model-value="form.notificationsEnabled = !!$event">
          {{ t('learning', 'Notifications enabled') }}
        </NcCheckboxRadioSwitch>
      </div>

      <div class="switch-row">
        <NcCheckboxRadioSwitch
          :model-value="form.fsrsDetailedStats"
          type="switch"
          :description="t('learning', 'Show detailed FSRS intervals, stability and recall estimates in Leitner mode.')"
          @update:model-value="form.fsrsDetailedStats = !!$event">
          {{ t('learning', 'Extended learning statistics') }}
        </NcCheckboxRadioSwitch>
      </div>

      <div class="switch-row lnc-a11y-toggle">
        <!-- The label says "calm display": ON means animations OFF, so the switch shows the inverse. -->
        <NcCheckboxRadioSwitch
          :model-value="!form.animationsEnabled"
          type="switch"
          :description="t('learning', 'Stoppt Avatar-Animationen unabhängig vom Betriebssystem. Setzt OS-Bewegungspräferenzen nie ausser Kraft.')"
          @update:model-value="onAnimationsEnabledChange(!$event)">
          {{ t('learning', 'Ruhige Darstellung (keine Avatar-Animationen)') }}
        </NcCheckboxRadioSwitch>
      </div>

      <!-- GitHub #99: brings back the archive confirmation after "Nicht mehr anzeigen" (CourseList).
           ON = the dialog explains first, i.e. archive_confirm_skip 'no'. Only where courses are archived. -->
      <div v-if="userRole === 'instructor'" class="switch-row archive-confirm-setting">
        <NcCheckboxRadioSwitch
          :model-value="form.archiveConfirm"
          type="switch"
          :description="t('learning', 'Vor dem Archivieren eines Kurses erklären, was sich für die Lernenden ändert, und nachfragen. Aus: „Archivieren“ archiviert sofort.')"
          @update:model-value="form.archiveConfirm = !!$event">
          {{ t('learning', 'Vor dem Archivieren erklären') }}
        </NcCheckboxRadioSwitch>
      </div>

      <!-- GitHub #104: with the assistant switched off by the admin there is nothing to set here.
           The user's own choice stays stored (the server keeps it) for when it comes back. -->
      <template v-if="virtuProfAvailable">
      <hr class="section-divider" />

      <h3>{{ t('learning', 'VirtuProf Settings') }}</h3>

      <!-- GitHub #58: the assistant's own switch heads its section; its other settings only show while
           it is on (they do nothing otherwise). Notifications, FSRS statistics and calm display are not
           VirtuProf settings and stay above. save() still sends every value. -->
      <div class="switch-row">
        <NcCheckboxRadioSwitch
          :model-value="form.virtuProfEnabled"
          type="switch"
          @update:model-value="form.virtuProfEnabled = !!$event">
          {{ t('learning', 'Virtual assistant') }}
        </NcCheckboxRadioSwitch>
      </div>

      <template v-if="form.virtuProfEnabled">
        <!-- GitHub #70: speech output, push-to-talk, voice language and the character belong to
             the AI assistant; with AI off they set nothing anyone hears or sees in a chat. They stay
             stored (save() sends them unchanged) and come back when the admin switches AI on. -->
        <template v-if="virtuProfAiEnabled">
        <p class="section-desc">{{ t('learning', 'Control whether VirtuProf reads answers aloud and whether push-to-talk is available in the chat bubble.') }}</p>

        <div class="switch-row">
          <NcCheckboxRadioSwitch
            :model-value="form.virtuProfTtsEnabled"
            type="switch"
            @update:model-value="form.virtuProfTtsEnabled = !!$event">
            {{ t('learning', 'Speech output') }}
          </NcCheckboxRadioSwitch>
        </div>

        <div class="switch-row">
          <NcCheckboxRadioSwitch
            :model-value="form.virtuProfSttEnabled"
            type="switch"
            @update:model-value="form.virtuProfSttEnabled = !!$event">
            {{ t('learning', 'Voice input (push-to-talk)') }}
          </NcCheckboxRadioSwitch>
        </div>
        </template>

        <div class="switch-row">
          <NcCheckboxRadioSwitch
            :model-value="form.botSoundsEnabled"
            type="switch"
            :description="t('learning', 'Short sound cues for bot interactions')"
            @update:model-value="onBotSoundsToggle(!!$event)">
            {{ t('learning', 'Bot sounds') }}
          </NcCheckboxRadioSwitch>
        </div>

        <template v-if="virtuProfAiEnabled">
        <div class="field-row">
          <label for="virtuprof-voice-lang">{{ t('learning', 'Voice language') }}</label>
          <select id="virtuprof-voice-lang" v-model="form.virtuProfVoiceLang" class="nc-input">
            <option
              v-for="option in voiceLanguageOptions"
              :key="option.value"
              :value="option.value">
              {{ option.label }}
            </option>
          </select>
        </div>

        <div ref="skinPickerRow" class="field-row">
          <label for="virtuprof-skin">{{ t('learning', 'Charakter-Auswahl') }}</label>
          <p class="field-desc">{{ t('learning', 'Welcher Lernbegleiter soll dich begleiten? Du siehst ihn sofort. Damit er bleibt, klicke auf „Einstellungen speichern“.') }}</p>
          <!-- GitHub #64: input-id puts the id on the combobox input the label points at; a plain
               id lands on the wrapper and leaves the input unnamed. -->
          <NcSelect
            input-id="virtuprof-skin"
            :model-value="selectedSkinOption"
            :options="skinOptions"
            :clearable="false"
            label-outside
            @update:model-value="onSkinChange">
            <template #option="option">
              <span class="skin-option-row">
                <SkinOptionPreview :skin-id="option.value" />
                <span class="skin-option-row__label">{{ option.label }}</span>
              </span>
            </template>
            <template #selected-option="option">
              <span class="skin-option-row">
                <SkinOptionPreview :skin-id="option.value" />
                <span class="skin-option-row__label">{{ option.label }}</span>
              </span>
            </template>
          </NcSelect>
        </div>
        </template>
      </template>
      </template>

      <!-- NcNoteCard has no action prop or event; the retry button lives in its slot (audit #104). -->
      <NcNoteCard v-if="error" type="error">
        <p>{{ error }}</p>
        <NcButton v-if="loadFailed" class="retry-load" @click="loadSettingsAndScroll">
          {{ t('learning', 'Retry') }}
        </NcButton>
      </NcNoteCard>
      <NcNoteCard v-if="saved" type="success">{{ t('learning', 'Settings saved') }}</NcNoteCard>

      <div class="actions">
        <!-- After a failed load the form holds defaults, not the user's settings: saving would
             overwrite every stored value with them (audit #104). -->
        <NcButton variant="primary" :disabled="saving || loadFailed" @click="save">
          {{ saving ? t('learning', 'Saving...') : t('learning', 'Einstellungen speichern') }}
        </NcButton>
      </div>

      <!-- GitHub #104: the introduction could only be seen once; skipping it by accident or a
           newer version with new slides left no way back. Hidden when the admin switched it off. -->
      <template v-if="onboardingEnabled">
        <hr class="section-divider" />
        <h3>{{ t('learning', 'Einführung') }}</h3>
        <p class="section-desc">{{ t('learning', 'Die Einführung vom ersten Start noch einmal ansehen. Dein Lernprofil und deine Kurse bleiben dabei unverändert.') }}</p>
        <NcButton class="restart-onboarding" @click="restartOnboarding">
          {{ t('learning', 'Einführung erneut zeigen') }}
        </NcButton>
      </template>

      <hr class="section-divider" />

      <h3 id="learning-profile" ref="learningProfileHeading" tabindex="-1">{{ t('learning', 'Learning Profile') }}</h3>
      <!-- GitHub #58: the profile is not VirtuProf-only (learning partners, class register, the
           instructors' class profile with each person's exam target); the text says so. -->
      <p class="section-desc">{{ t('learning', 'VirtuProf nutzt dein Lernprofil (wenn eingeschaltet), um Erklärungen anzupassen. Außerdem findet es passende Lernpartner. Mit der Sichtbarkeit „Kurs“ oder „Öffentlich“ erscheinst du im Klassenbuch deiner Kurse, und die Kursleitung sieht im Klassenprofil dein Prüfungsziel mit Datum sowie Erfahrungsstufe und Lernstunden zusammengefasst mit den anderen.') }}</p>

      <details class="data-transparency">
        <summary class="data-transparency__toggle">
          {{ t('learning', 'What happens with my data?') }}
        </summary>
        <div class="data-transparency__body">
          <!-- Phone gate: the table scrolls inside its own region instead of running off the edge. -->
          <div
            class="table-scroll"
            role="region"
            :aria-label="t('learning', 'What happens with my data?')"
            tabindex="0"
            data-scroll-x>
            <table class="data-transparency__table">
              <thead>
                <tr>
                  <th>{{ t('learning', 'Data') }}</th>
                  <th>{{ t('learning', 'Stored') }}</th>
                  <th>{{ t('learning', 'Who sees it') }}</th>
                  <th>{{ t('learning', 'External') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <td>{{ t('learning', 'Learning profile (role, goals, strengths)') }}</td>
                  <td>{{ t('learning', 'This server only') }}</td>
                  <td>{{ t('learning', 'Du und VirtuProf. Bei Sichtbarkeit „Kurs“ oder „Öffentlich“ auch deine Kurse: Kurzbio und Hilfe-Themen im Klassenbuch, dein Prüfungsziel mit Datum für die Kursleitung') }}</td>
                  <td>{{ t('learning', 'KI-Dienst (nur mit deiner Einwilligung)') }}</td>
                </tr>
                <tr>
                  <td>{{ t('learning', 'Help offer / help wanted') }}</td>
                  <td>{{ t('learning', 'This server only') }}</td>
                  <td>{{ t('learning', 'Depends on visibility setting') }}</td>
                  <td>—</td>
                </tr>
                <tr>
                  <td>{{ t('learning', 'Learning progress (XP, streaks, boxes)') }}</td>
                  <td>{{ t('learning', 'This server only') }}</td>
                  <td>{{ t('learning', 'You + instructor (aggregated)') }}</td>
                  <td>{{ t('learning', 'KI-Dienst (nur mit deiner Einwilligung)') }}</td>
                </tr>
                <tr>
                  <td>{{ t('learning', 'Chat messages with VirtuProf') }}</td>
                  <td>{{ t('learning', 'Browser (localStorage) und auf diesem Server: deine letzten Nachrichten mit den Antworten, ältere als Zusammenfassung') }}</td>
                  <td>{{ t('learning', 'Only you') }}</td>
                  <td>{{ t('learning', 'KI-Dienst (nur mit deiner Einwilligung)') }}</td>
                </tr>
                <tr>
                  <td>{{ t('learning', 'Answers in training / exam') }}</td>
                  <td>{{ t('learning', 'This server only') }}</td>
                  <td>{{ t('learning', 'You + instructor (aggregated)') }}</td>
                  <td>{{ t('learning', 'KI-Dienst (nur mit deiner Einwilligung)') }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <p class="data-transparency__note">
            {{ t('learning', 'Du kannst dein Lernprofil oben zurücksetzen und den Chatverlauf im VirtuProf-Fenster löschen. Deine Daten bleiben auf diesem Server – außer du stimmst der KI-Nutzung zu: Dann gehen die in der Einwilligung genannten Daten an den KI-Dienst. Kein Tracking, keine Werbung, kein Datenverkauf.') }}
          </p>
          <!-- GitHub #104: deleting the chat history was only possible in the assistant's window;
               with the assistant switched off by the admin that window is gone, the data is not. -->
          <div class="chat-history-delete">
            <NcButton v-if="!chatDeleteConfirm" ref="chatDeleteTrigger" variant="secondary" :disabled="chatDeleting" @click="openChatDeleteConfirm">
              {{ t('learning', 'Chatverlauf mit VirtuProf löschen') }}
            </NcButton>
            <div v-else class="chat-history-delete__confirm" role="group" :aria-label="t('learning', 'Chatverlauf mit VirtuProf löschen')">
              <p>{{ t('learning', 'Wirklich den ganzen Chatverlauf löschen? Das lässt sich nicht rückgängig machen.') }}</p>
              <NcButton ref="chatDeleteConfirmButton" variant="error" :disabled="chatDeleting" @click="deleteChatHistory">
                {{ t('learning', 'Delete') }}
              </NcButton>
              <NcButton variant="tertiary" :disabled="chatDeleting" @click="closeChatDeleteConfirm">
                {{ t('learning', 'Abbrechen') }}
              </NcButton>
            </div>
            <!-- always rendered: a live region inserted together with its text is often not read out -->
            <p class="chat-history-delete__result" role="status">{{ chatDeleteResult }}</p>
          </div>
        </div>
      </details>

      <details ref="profileEditor" class="profile-editor">
        <summary>
          {{ t('learning', 'Lernprofil ansehen und bearbeiten') }}
          <span v-if="telosLoading">{{ t('learning', 'Loading...') }}</span>
          <!-- closed, the draft and its save button are out of sight -->
          <span v-else-if="telosDirty" class="profile-editor__draft">{{ t('learning', 'Noch nicht gespeichert') }}</span>
          <span v-else-if="!telosLoadFailed">{{ hasProfileData ? t('learning', 'Angaben vorhanden') : t('learning', 'Noch keine Angaben') }}</span>
        </summary>
        <div v-if="!telosLoading" class="profile-editor__body">
          <div class="profile-stats-grid">
            <!-- GitHub #36/#58: with gamification off the stored level and XP are frozen old values -->
            <template v-if="gamificationEnabled">
              <div class="profile-stat-card">
                <span class="profile-stat-label">{{ t('learning', 'Level') }}</span>
                <strong class="profile-stat-value">{{ userState.xp?.level || 1 }}</strong>
              </div>
              <div class="profile-stat-card">
                <span class="profile-stat-label">{{ t('learning', 'XP') }}</span>
                <strong class="profile-stat-value">{{ userState.xp?.total_xp || 0 }}</strong>
              </div>
              <div class="profile-stat-card">
                <span class="profile-stat-label">{{ t('learning', 'Streak') }}</span>
                <strong class="profile-stat-value">{{ userState.streak?.current_streak || 0 }}</strong>
              </div>
              <div class="profile-stat-card">
                <span class="profile-stat-label">{{ t('learning', 'Badges') }}</span>
                <strong class="profile-stat-value">{{ (userState.badges || []).length }}</strong>
              </div>
            </template>
            <div class="profile-stat-card">
              <span class="profile-stat-label">{{ t('learning', 'Mastered') }}</span>
              <strong class="profile-stat-value">{{ profileSummary.total_mastered || 0 }}</strong>
            </div>
            <div class="profile-stat-card">
              <span class="profile-stat-label">{{ t('learning', 'Accuracy') }}</span>
              <strong class="profile-stat-value">{{ profileSummary.overall_accuracy || 0 }}%</strong>
            </div>
          </div>

          <div class="profile-form-grid">
            <div class="field-row">
              <label for="telos-role">{{ t('learning', 'Current role / background') }}</label>
              <input id="telos-role" v-model="telosForm.telos.role" class="nc-input nc-input--wide" type="text">
            </div>

            <div class="field-row">
              <label for="telos-experience">{{ t('learning', 'Experience level') }}</label>
              <select id="telos-experience" v-model="telosForm.telos.experience_level" class="nc-input nc-input--wide">
                <option value="beginner">{{ t('learning', 'Beginner') }}</option>
                <option value="intermediate">{{ t('learning', 'Intermediate') }}</option>
                <option value="advanced">{{ t('learning', 'Advanced') }}</option>
              </select>
            </div>

            <div class="field-row">
              <label for="telos-target-cert">{{ t('learning', 'Target certification') }}</label>
              <input id="telos-target-cert" v-model="telosForm.telos.target_cert" class="nc-input nc-input--wide" type="text">
            </div>

            <div class="field-row">
              <label for="telos-target-date">{{ t('learning', 'Target date') }}</label>
              <input id="telos-target-date" v-model="telosForm.telos.target_date" class="nc-input nc-input--wide" type="date">
            </div>

            <div class="field-row">
              <label for="telos-hours">{{ t('learning', 'Hours per week') }}</label>
              <input id="telos-hours" v-model="telosForm.telos.hours_per_week" class="nc-input nc-input--wide" type="number" min="0" step="0.5">
            </div>

            <div class="field-row">
              <label for="telos-style">{{ t('learning', 'Learning style') }}</label>
              <select id="telos-style" v-model="telosForm.telos.learning_style" class="nc-input nc-input--wide">
                <option value="solo">{{ t('learning', 'Solo') }}</option>
                <option value="group">{{ t('learning', 'Group') }}</option>
                <option value="mixed">{{ t('learning', 'Mixed') }}</option>
              </select>
            </div>

            <div class="field-row field-row--full">
              <label for="telos-strengths">{{ t('learning', 'Strengths') }}</label>
              <textarea id="telos-strengths" v-model="telosForm.telos.strengths" class="nc-textarea nc-textarea--profile" rows="2" :placeholder="t('learning', 'Comma-separated topics you already know well')" />
            </div>

            <div class="field-row field-row--full">
              <label for="telos-weaknesses">{{ t('learning', 'Weaknesses') }}</label>
              <textarea id="telos-weaknesses" v-model="telosForm.telos.weaknesses" class="nc-textarea nc-textarea--profile" rows="2" :placeholder="t('learning', 'Comma-separated topics you still struggle with')" />
            </div>

            <div class="field-row field-row--full">
              <label for="telos-motivation">{{ t('learning', 'Motivation') }}</label>
              <textarea id="telos-motivation" v-model="telosForm.telos.motivation" class="nc-textarea nc-textarea--profile" rows="2" />
            </div>

            <div class="field-row field-row--full">
              <label for="telos-notes">{{ t('learning', 'Notes') }}</label>
              <textarea id="telos-notes" v-model="telosForm.telos.notes" class="nc-textarea nc-textarea--profile" rows="2" />
            </div>

            <div class="field-row field-row--full">
              <label for="telos-bio">{{ t('learning', 'Short bio') }}</label>
              <textarea id="telos-bio" v-model="telosForm.bio" class="nc-textarea nc-textarea--profile" rows="2" />
            </div>

            <div class="field-row field-row--full">
              <label for="telos-help-offer">{{ t('learning', 'I can help with...') }}</label>
              <textarea id="telos-help-offer" v-model="telosForm.help_offer" class="nc-textarea nc-textarea--profile" rows="2" :placeholder="t('learning', 'Comma-separated topics')" />
            </div>

            <div class="field-row field-row--full">
              <label for="telos-help-wanted">{{ t('learning', 'I need help with...') }}</label>
              <textarea id="telos-help-wanted" v-model="telosForm.help_wanted" class="nc-textarea nc-textarea--profile" rows="2" :placeholder="t('learning', 'Comma-separated topics')" />
            </div>

            <div class="field-row">
              <label for="telos-visibility">{{ t('learning', 'Visibility') }}</label>
              <select id="telos-visibility" v-model="telosForm.visibility" class="nc-input nc-input--wide">
                <option value="private">{{ t('learning', 'Private') }}</option>
                <option value="course">{{ t('learning', 'Course') }}</option>
                <option value="public">{{ t('learning', 'Public') }}</option>
              </select>
              <small class="field-hint">{{ visibilityHint }}</small>
            </div>
          </div>

          <div v-if="weakestTopics.length" class="weak-topics">
            <strong>{{ t('learning', 'Current weakest topics') }}</strong>
            <ul class="weak-topics-list">
              <li v-for="topic in weakestTopics.slice(0, 5)" :key="topic.pool_id">
                {{ topic.pool_name }} · {{ topic.error_rate }}%
              </li>
            </ul>
          </div>

          <div class="actions">
            <NcButton variant="primary" :disabled="telosSaving" @click="saveTelosProfile">
              {{ telosSaving ? t('learning', 'Saving...') : t('learning', 'Save learning profile') }}
            </NcButton>
            <NcButton variant="secondary" :disabled="telosSaving" @click="confirmResetProfile">
              {{ t('learning', 'Reset profile') }}
            </NcButton>
          </div>
        </div>
      </details>

      <NcNoteCard v-if="telosError" type="error" role="alert">{{ telosError }}</NcNoteCard>
      <NcNoteCard v-if="telosSaved" type="success">{{ t('learning', 'Learning profile saved') }}</NcNoteCard>

      <template v-if="!telosLoading">
        <div class="export-data-row">
          <div>
            <strong>{{ t('learning', 'Data export') }}</strong>
            <p class="field-desc">{{ t('learning', 'Download your learning profile, progress, badges, sessions and course memberships as JSON.') }}</p>
          </div>
          <NcButton variant="secondary" @click="downloadMyData">
            {{ t('learning', 'Export my data') }}
          </NcButton>
        </div>
      </template>

      <!-- GitHub #70: with AI off and no consent on record there is nothing to agree to and nothing
           to revoke, so the section is left out. A stored consent (or an unreadable status) keeps it:
           revoking must stay possible whatever the AI switch says. -->
      <template v-if="showConsentSection">
      <hr class="section-divider" />

      <h3>{{ t('learning', 'KI-Einwilligung') }}</h3>
      <div v-if="consentLoading" class="loading">
        <NcLoadingIcon :size="20" />
        <span>{{ t('learning', 'Loading...') }}</span>
      </div>
      <template v-else>
        <p class="section-desc">
          <template v-if="consentState === 'valid'">
            {{ t('learning', 'Du hast zugestimmt, dass deine Eingaben an {provider} gesendet werden. Du kannst das jederzeit widerrufen.', { provider: consentProvider }) }}
          </template>
          <template v-else-if="consentState === 'stored'">
            {{ t('learning', 'Eine Einwilligung von dir ist noch gespeichert, gilt aber gerade nicht, zum Beispiel weil die KI ausgeschaltet ist oder der KI-Dienst gewechselt hat. Sie kann wieder gelten, wenn der Betreiber denselben Dienst wieder einschaltet. Widerrufe sie, wenn du das nicht möchtest.') }}
          </template>
          <template v-else-if="consentState === 'unknown'">
            {{ t('learning', 'Der Stand deiner KI-Einwilligung konnte nicht geladen werden. Du kannst sie trotzdem widerrufen.') }}
          </template>
          <!-- Fresh-eyes review (GitHub #36): with AI off no dialog ever asks; the text pointed to one. -->
          <template v-else-if="consentAiOff">
            {{ t('learning', 'KI-Funktionen sind auf dieser Installation ausgeschaltet. Es gibt nichts, dem du zustimmen musst.') }}
          </template>
          <template v-else>
            {{ t('learning', 'Du hast der KI-Nutzung nicht zugestimmt. KI-Funktionen bleiben aus, bis du im Dialog zustimmst.') }}
          </template>
        </p>
        <NcNoteCard v-if="consentRevoked" type="success">{{ t('learning', 'Einwilligung widerrufen. Das gilt für alle KI-Anfragen, die ab jetzt beginnen.') }}</NcNoteCard>
        <NcNoteCard v-if="consentError" type="error">{{ consentError }}</NcNoteCard>
        <div v-if="consentCanRevoke" class="actions">
          <NcButton variant="secondary" :disabled="consentRevoking" @click="revokeAiConsent">
            {{ t('learning', 'KI-Einwilligung widerrufen') }}
          </NcButton>
        </div>
      </template>
      </template>

      <hr class="section-divider" />

      <h3 id="calendar-sync-heading">{{ t('learning', 'Calendar Sync') }}</h3>
      <p class="section-desc">{{ t('learning', 'Subscribe to your due cards in any calendar app (Google Calendar, Thunderbird, iOS, etc.).') }}</p>

      <div v-if="calTokenLoading" class="loading">
        <NcLoadingIcon :size="20" />
        <span>{{ t('learning', 'Loading...') }}</span>
      </div>

      <template v-else>
        <div class="ics-url-row">
          <input
            ref="icsUrlInput"
            class="nc-input ics-url-input"
            type="text"
            aria-labelledby="calendar-sync-heading"
            readonly
            :value="icsUrl"
            @click="copyIcsUrl" />
          <NcButton variant="secondary" :disabled="copyingUrl" @click="copyIcsUrl">
            {{ copyingUrl ? t('learning', 'Copied!') : t('learning', 'Copy URL') }}
          </NcButton>
        </div>
        <NcNoteCard v-if="icsUrlCopied" type="success">{{ t('learning', 'URL copied to clipboard') }}</NcNoteCard>
        <div class="regenerate-row">
          <NcButton variant="tertiary" :disabled="regenerating" @click="regenerateToken">
            {{ regenerating ? t('learning', 'Regenerating...') : t('learning', 'Regenerate token') }}
          </NcButton>
          <span class="regenerate-hint">{{ t('learning', 'This will invalidate the current URL.') }}</span>
        </div>
      </template>

      <hr class="section-divider" />
      <PrivacyInfo :ai-notice="privacyAiNotice" :operator="operator" collapsible />
    </div>
  </div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import PrivacyInfo from './PrivacyInfo.vue'
import { parseOperator } from '../utils/operatorInfo.js'
import { contentLanguageOptions, contentLanguageOrEmpty } from '../utils/contentLanguages.js'
import SkinOptionPreview from './SkinOptionPreview.vue'
import hintMixin from '../hintMixin.js'
import { novaAudio } from '../utils/nova-audio-manager.js'
import {
  applyTelosToForm,
  buildTelosPayload,
  createTelosForm,
  LEARNING_PROFILE_SECTION,
} from '../utils/telosProfile.js'
import { useOptionalVirtuProfStore } from '../stores/virtuProfStore.js'
import { useA11yStore } from '../stores/a11yStore.js'
import { useSkinStore } from '../stores/skinStore.js'
import { fetchConsentStatus, revokeConsent, notifyConsentChanged, onConsentChanged } from '../utils/aiConsent.js'

const VOICE_LANGUAGE_OPTIONS = [
  { value: 'de-DE', label: 'Deutsch' },
  { value: 'en-US', label: 'English' },
  { value: 'ru-RU', label: 'Russkii' },
  { value: 'ar-SA', label: 'al arabiyya' },
  { value: 'tr-TR', label: 'Turkce' },
  { value: 'fr-FR', label: 'Francais' },
  { value: 'es-ES', label: 'Espanol' },
  { value: 'zh-CN', label: 'Zhongwen' },
  { value: 'ja-JP', label: 'Nihongo' },
  { value: 'ko-KR', label: 'Hanguk-eo' },
  { value: 'pt-BR', label: 'Portugues (Brasil)' },
  { value: 'it-IT', label: 'Italiano' },
  { value: 'pl-PL', label: 'Polski' },
  { value: 'nl-NL', label: 'Nederlands' },
  { value: 'uk-UA', label: 'Ukrainska' },
]

export default {
  name: 'PersonalSettings',
  components: { NcButton, NcCheckboxRadioSwitch, NcLoadingIcon, NcNoteCard, NcSelect, PrivacyInfo, SkinOptionPreview },
  mixins: [hintMixin],
  props: {
    // GitHub #104: true inside the app, which opens the introduction itself. On Nextcloud's own
    // settings page (personal-settings.js) nobody listens, so the button goes to the app instead.
    canRestartOnboarding: {
      type: Boolean,
      default: false,
    },
    userRole: {
      type: String,
      default: 'student',
    },
    studentViewOverride: {
      type: Boolean,
      default: false,
    },
  },
  emits: ['content-language-changed', 'virtuprof-enabled-changed', 'fsrs-detailed-stats-changed', 'restart-onboarding', 'student-view-override-changed'],
  data() {
    return {
      loading: true,
      saving: false,
      error: '',
      saved: false,
      loadFailed: false,
      // GitHub #57: closing the skin hint must re-render it; localStorage alone is not reactive
      skinHintClosed: false,
      // GitHub #36/#58: the admin's global gamification switch, from the same /settings/personal
      // answer App.vue reads; with it off there is no level, XP, streak, badge or daily challenge.
      gamificationEnabled: true,
      form: {
        dailyChallengeEnabled: true,
        contentLanguage: '',
        virtuProfEnabled: true,
        virtuProfTtsEnabled: false,
        virtuProfSttEnabled: false,
        botSoundsEnabled: false,
        virtuProfVoiceLang: 'de-DE',
        notificationsEnabled: true,
        fsrsDetailedStats: false,
        animationsEnabled: true,
        skinId: 'nova',
        // GitHub #99: the inverse of archive_confirm_skip
        archiveConfirm: true,
      },
      // the archive_confirm_skip value read from the server, so save() only writes a change
      archiveConfirmLoaded: true,
      // AI consent (5.7.0): status from the server; revoking is DELETE, granting stays in the dialog
      consentLoading: true,
      consentValid: false,
      // a consent is on record (ai_consent_version) even when it does not count right now:
      // AI switched off or another recipient — it would count again if the admin switches back
      consentStored: false,
      // the status could not be read: nothing is claimed, the revocation stays available
      consentStatusFailed: false,
      consentProvider: '',
      // The status says ai_enabled: false when the admin switched AI off (GitHub #36).
      consentAiOff: false,
      // VirtuProf's state (GET /api/virtuprof/state ai_enabled): whether the admin's AI is
      // available. Default on, so a failed read leaves the settings as they were (GitHub #70).
      virtuProfAiEnabled: true,
      // GitHub #104: the admin's switches for the assistant and the introduction (GET
      // /api/settings/personal); unknown counts as on, the old behaviour.
      virtuProfAvailable: true,
      onboardingEnabled: true,
      chatDeleteConfirm: false,
      chatDeleting: false,
      chatDeleteResult: '',
      consentRecipient: null,
      consentLoaded: false,
      consentRevoking: false,
      // the operator an admin entered, for the privacy section; null = none (neutral hint)
      operator: null,
      consentRevoked: false,
      consentError: '',
      // Calendar token
      calTokenLoading: true,
      icsUrl: '',
      copyingUrl: false,
      icsUrlCopied: false,
      regenerating: false,
      telosLoading: true,
      telosLoadFailed: false,
      telosSaving: false,
      telosError: '',
      telosSaved: false,
      telosForm: createTelosForm(),
      telosStored: JSON.stringify(buildTelosPayload(createTelosForm())),
      weakestTopics: [],
      profileSummary: {
        total_questions: 0,
        total_mastered: 0,
        overall_accuracy: 0,
      },
      userState: {
        xp: { total_xp: 0, level: 1 },
        streak: { current_streak: 0 },
        badges: [],
      },
    }
  },
  computed: {
    telosDirty() {
      return JSON.stringify(buildTelosPayload(this.telosForm)) !== this.telosStored
    },
    hasProfileData() {
      // Reset stores zero hours and the default selection in each dropdown.
      const defaults = createTelosForm()
      const { telos, bio, help_offer, help_wanted, visibility } = this.telosForm
      return visibility !== defaults.visibility || [bio, help_offer, help_wanted].some(value => value.trim())
        || Object.entries(telos).some(([key, value]) => key === 'hours_per_week'
          ? Number(value) > 0
          : value.trim() !== defaults.telos[key])
    },
    // The content languages with their labels (TranslationService::ALLOWED_LANGS), fr/uk since 5.18.0.
    contentLanguageOptions() {
      return contentLanguageOptions()
    },
    // 'valid' | 'stored' (on record, not counting right now) | 'unknown' (status read failed) | 'none'
    consentState() {
      if (this.consentStatusFailed) return 'unknown'
      if (this.consentValid) return 'valid'
      if (this.consentStored) return 'stored'
      return 'none'
    },
    consentCanRevoke() {
      return this.consentState !== 'none'
    },
    // GitHub #70: hidden only when the status says AI is off and there is no consent to revoke;
    // the answer to a revocation just made stays visible.
    showConsentSection() {
      if (this.consentRevoked || this.consentError) return true
      return !(this.consentAiOff && !this.consentCanRevoke)
    },
    // Who receives AI data right now, for the privacy section. Null until the status is read (no
    // guess), {active: false} when AI is switched off.
    privacyAiNotice() {
      if (!this.consentLoaded) return null
      const r = this.consentRecipient
      return r ? { active: true, provider: r.name || '', region: r.region || 'unknown' } : { active: false }
    },
    showSkinPickerHint() {
      const HINT_ID = 'skin-picker-v440'
      // GitHub #57: the skins are VirtuProf's; with the assistant off the hint points at nothing.
      // Checked before the 7-day window starts, so it starts when the hint can actually be seen.
      // A failed load leaves virtuProfEnabled at its default (true), not the user's value.
      if (this.skinHintClosed || this.loading || this.loadFailed || this.virtuProfAvailable === false || !this.form.virtuProfEnabled || !this.virtuProfAiEnabled) return false
      if (this.hintDismissed(HINT_ID)) return false

      const SHOWN_KEY = `learning-hint-${HINT_ID}-shown-at`
      let shownAt
      // a blocked storage throws on read too; it must not take the whole page down (#57)
      try { shownAt = parseInt(localStorage.getItem(SHOWN_KEY) || '0', 10) } catch (e) { shownAt = 0 }
      if (!shownAt) {
        shownAt = Date.now()
        try { localStorage.setItem(SHOWN_KEY, String(shownAt)) } catch (e) { /* ignore — private mode */ }
      }
      const SEVEN_DAYS_MS = 7 * 24 * 60 * 60 * 1000
      return (Date.now() - shownAt) < SEVEN_DAYS_MS
    },
    skinOptions() {
      // Pass character display name through `t('learning', ...)` so the picker
      // dropdown shows the user's locale-translated label (Phase 153 Plan 06).
      // The l10n catalog (app/l10n/{de,en,fr,ru,ar}.json) keys ARE the source
      // German names from characters.js — passing c.name as the source string
      // resolves to the locale value (e.g. fr.json["Der Theoretiker"] →
      // "Le Théoricien"). When no translation exists (legacy skins), gettext
      // falls back to the source string unchanged. Auto-fix Rule 1 — Plan 04
      // shipped this raw, breaking I18N-01 picker labels.
      return useSkinStore().availableSkins.map(c => ({ value: c.id, label: this.t('learning', c.name) }))
    },
    selectedSkinOption() {
      return this.skinOptions.find(o => o.value === this.form.skinId) || this.skinOptions[0] || null
    },
    voiceLanguageOptions() {
      return VOICE_LANGUAGE_OPTIONS
    },
    visibilityHint() {
      const hints = {
        // GitHub #58: "public" is shown nowhere outside courses (ClassbookService, buddies); the
        // hints say what each setting really shows and to whom.
        private: t('learning', 'Nur VirtuProf nutzt dein Profil, niemand sonst sieht es. Du erscheinst dann nicht im Klassenbuch deiner Kurse.'),
        course: t('learning', 'Mitglieder deiner Kurse sehen im Klassenbuch deine Kurzbio und Hilfe-Themen. Die Kursleitung sieht dein Prüfungsziel mit Datum.'),
        public: t('learning', 'Wie „Kurs“: Learning zeigt Profile nur innerhalb deiner Kurse. Mitglieder sehen deine Kurzbio und Hilfe-Themen, die Kursleitung dein Prüfungsziel mit Datum.'),
      }
      return hints[this.telosForm.visibility] || hints.private
    },
  },
  watch: {
    '$route.fullPath'() {
      this.scrollToRequestedSection()
    },
  },
  mounted() {
    // Nextcloud's standalone settings page has no Vue Router.
    if (!this.$route) window.addEventListener('hashchange', this.scrollToRequestedSection)
    this.loadSettingsAndScroll()
    this.loadCalendarToken()
    this.loadLearningProfile()
    this.loadConsent()
    this.loadOperator()
    this._offConsentChanged = onConsentChanged((valid) => {
      this.consentValid = valid
      if (!valid) this.consentStored = false
      this.loadConsent()
    })
  },
  beforeUnmount() {
    window.removeEventListener('hashchange', this.scrollToRequestedSection)
    if (typeof this._offConsentChanged === 'function') {
      this._offConsentChanged()
      this._offConsentChanged = null
    }
  },
  methods: {
    // Keyboard users keep their place: the swapped-in buttons get the focus.
    openChatDeleteConfirm() {
      this.chatDeleteConfirm = true
      this.$nextTick(() => this.focusRef('chatDeleteConfirmButton'))
    },
    closeChatDeleteConfirm() {
      this.chatDeleteConfirm = false
      this.$nextTick(() => this.focusRef('chatDeleteTrigger'))
    },
    focusRef(name) {
      const ref = this.$refs?.[name]
      const el = ref?.$el || ref
      el?.focus?.()
    },
    async deleteChatHistory() {
      this.chatDeleting = true
      this.chatDeleteResult = ''
      try {
        await axios.delete(generateUrl('/apps/learning/api/virtu-prof/chat-history'))
        this.chatDeleteResult = t('learning', 'Chatverlauf gelöscht.')
        // the docked assistant on the same page shows its copy until told
        useOptionalVirtuProfStore()?.clearedChatHistory()
        this.closeChatDeleteConfirm()
      } catch (e) {
        this.chatDeleteResult = t('learning', 'Der Chatverlauf konnte nicht gelöscht werden. Bitte versuche es später erneut.')
      } finally {
        this.chatDeleting = false
      }
    },
    restartOnboarding() {
      if (this.canRestartOnboarding) {
        this.$emit('restart-onboarding')
        return
      }
      window.location.assign(generateUrl('/apps/learning/') + '?intro=replay')
    },
    closeSkinPickerHint() {
      this.dismissHint('skin-picker-v440')
      this.skinHintClosed = true
    },
    /** GitHub #57: the hint leads straight to the character picker and counts as seen. */
    goToSkinPicker() {
      const row = this.$refs.skinPickerRow
      this.closeSkinPickerHint()
      if (!row) return
      if (typeof row.scrollIntoView === 'function') {
        row.scrollIntoView({ block: 'center' })
      }
      const input = row.querySelector('input')
      if (input && typeof input.focus === 'function') {
        input.focus({ preventScroll: true })
      }
    },
    loadSettingsAndScroll() {
      // The settings form (including the heading) is mounted anew on retry.
      this.load().then(() => this.scrollToRequestedSection())
    },
    scrollToRequestedSection() {
      const section = this.$route ? this.$route.query?.section : new URLSearchParams(window.location.search).get('section')
      const hash = this.$route?.hash ?? window.location.hash
      if (this.loading || (section !== LEARNING_PROFILE_SECTION && hash !== '#' + LEARNING_PROFILE_SECTION)) return
      this.$nextTick(() => {
        if (this.$refs.profileEditor) this.$refs.profileEditor.open = true
        const heading = this.$refs.learningProfileHeading
        heading?.focus?.({ preventScroll: true })
        heading?.scrollIntoView?.({ block: 'start' })
      })
    },
    async loadConsent() {
      try {
        const status = await fetchConsentStatus()
        this.consentValid = !!status?.valid
        // only a consent for the current text can count again (AI back on, same recipient); one for
        // an older text (upgraded users keep '2.0') never does and needs a new consent anyway
        this.consentStored = !!status?.ai_consent_version && status.ai_consent_version === status.current_version
        this.consentStatusFailed = false
        this.consentProvider = status?.recipient?.name || ''
        this.consentAiOff = status?.ai_enabled === false
        this.consentRecipient = status?.recipient || null
        this.consentLoaded = true
      } catch (e) {
        this.consentValid = false
        this.consentStatusFailed = true
      } finally {
        this.consentLoading = false
      }
    },
    async revokeAiConsent() {
      this.consentRevoking = true
      this.consentError = ''
      this.consentRevoked = false
      try {
        await revokeConsent()
      } catch (e) {
        this.consentError = t('learning', 'Deine Einwilligung konnte nicht widerrufen werden. Bitte versuche es erneut.')
        this.consentRevoking = false
        return
      }
      this.consentValid = false
      this.consentStored = false
      this.consentStatusFailed = false
      this.consentRevoked = true
      this.consentRevoking = false
      notifyConsentChanged(false)
    },
    async loadCalendarToken() {
      this.calTokenLoading = true
      try {
        const response = await axios.get(generateUrl('/apps/learning/api/v1/user/calendar-token'))
        this.icsUrl = response.data.url || ''
      } catch (e) {
        // non-critical, ignore
      } finally {
        this.calTokenLoading = false
      }
    },
    async copyIcsUrl() {
      if (!this.icsUrl) return
      try {
        await navigator.clipboard.writeText(this.icsUrl)
        this.copyingUrl = true
        this.icsUrlCopied = true
        setTimeout(() => { this.copyingUrl = false; this.icsUrlCopied = false }, 2000)
      } catch (e) {
        // Fallback: select the input
        this.$refs.icsUrlInput?.select()
      }
    },
    async regenerateToken() {
      this.regenerating = true
      try {
        const response = await axios.post(generateUrl('/apps/learning/api/v1/user/calendar-token/regenerate'))
        this.icsUrl = response.data.url || ''
        this.icsUrlCopied = false
      } catch (e) {
        // non-critical
      } finally {
        this.regenerating = false
      }
    },
    /** Non-critical: without an answer the privacy section shows the neutral hint. */
    async loadOperator() {
      try {
        const response = await axios.get(generateUrl('/apps/learning/api/legal/operator'))
        this.operator = parseOperator(response.data?.operator)
      } catch (e) {
        this.operator = null
      }
    },
    async load() {
      this.loading = true
      this.error = ''
      this.loadFailed = false
      try {
        const [settingsResponse, virtuProfResponse] = await Promise.all([
          axios.get(generateUrl('/apps/learning/api/settings/personal')),
          axios.get(generateUrl('/apps/learning/api/virtuprof/state')),
        ])
        const data = settingsResponse.data || {}
        const virtuProfData = virtuProfResponse.data || {}
        this.gamificationEnabled = data.gamification_enabled !== false
        this.virtuProfAvailable = data.virtuprof_available !== false
        this.onboardingEnabled = data.onboarding_enabled !== false
        this.form.dailyChallengeEnabled = (data.daily_challenge || 'yes') === 'yes'
        this.form.contentLanguage = contentLanguageOrEmpty(data.content_language)
        this.form.virtuProfEnabled = (data.virtuprof_enabled || 'yes') !== 'no'
        this.virtuProfAiEnabled = virtuProfData.ai_enabled !== false
        this.form.virtuProfTtsEnabled = virtuProfData.tts_enabled === true
        this.form.virtuProfSttEnabled = virtuProfData.stt_enabled === true
        this.form.botSoundsEnabled = virtuProfData.bot_sounds_enabled === true
        novaAudio.setEnabled(this.form.botSoundsEnabled)
        this.form.virtuProfVoiceLang = VOICE_LANGUAGE_OPTIONS.some(option => option.value === virtuProfData.voice_lang)
          ? virtuProfData.voice_lang
          : 'de-DE'
        this.form.notificationsEnabled = (data.notifications_enabled || 'yes') === 'yes'
        this.form.fsrsDetailedStats = (data.fsrs_detailed_stats || 'no') === 'yes'
        this.form.animationsEnabled = (data.animations_enabled || 'yes') !== 'no'
        this.form.archiveConfirm = data.archive_confirm_skip !== 'yes'
        this.archiveConfirmLoaded = this.form.archiveConfirm
        // Hydrate the a11y store so the WAAPI gate sees the server value on first paint.
        useA11yStore().loadFromServerPayload(data)
        // Hydrate the skin store from /api/virtuprof/state payload (Pattern A)
        this.form.skinId = virtuProfData.skin || 'nova'
        useSkinStore().loadFromServerPayload(virtuProfData)
      } catch (e) {
        this.loadFailed = true
        this.error = t('learning', 'Failed to load settings')
      } finally {
        this.loading = false
      }
    },
    async loadLearningProfile() {
      this.telosLoading = true
      this.telosLoadFailed = false
      this.telosError = ''
      try {
        const [telosResponse, profileResponse, stateResponse] = await Promise.all([
          axios.get(generateUrl('/apps/learning/api/profile/telos')),
          axios.get(generateUrl('/apps/learning/api/profile')),
          axios.get(generateUrl('/apps/learning/api/v1/user/state')),
        ])
        this.telosForm = applyTelosToForm(telosResponse.data)
        this.telosStored = JSON.stringify(buildTelosPayload(this.telosForm))
        // Fresh-eyes C3 (#36): a pool nobody answered yet carries the neutral 50 % and is no weakness.
        // Payloads cached before the flag existed have no answered key and keep their pools.
        this.weakestTopics = (Array.isArray(profileResponse.data?.weakest_topics) ? profileResponse.data.weakest_topics : [])
          .filter((topic) => topic?.answered !== false)
        this.profileSummary = profileResponse.data?.summary || this.profileSummary
        this.userState = stateResponse.data || this.userState
      } catch (e) {
        this.telosLoadFailed = true
        this.telosError = t('learning', 'Failed to load learning profile')
      } finally {
        this.telosLoading = false
      }
    },
    downloadMyData() {
      window.location.href = generateUrl('/apps/learning/api/export/my-data')
    },
    confirmResetProfile() {
      if (!window.confirm(t('learning', 'This will clear your learning profile. VirtuProf will no longer give personalized tips. Continue?'))) {
        return
      }
      this.resetProfile()
    },
    async resetProfile() {
      this.telosSaving = true
      this.telosError = ''
      this.telosSaved = false
      try {
        await axios.post(generateUrl('/apps/learning/api/profile/telos'), buildTelosPayload(createTelosForm()))
        this.telosForm = createTelosForm()
        this.telosStored = JSON.stringify(buildTelosPayload(this.telosForm))
        this.telosSaved = true
        await this.loadLearningProfile()
      } catch (e) {
        this.telosError = e?.response?.data?.error || t('learning', 'Failed to reset profile')
      } finally {
        this.telosSaving = false
      }
    },
    async saveTelosProfile() {
      this.telosSaving = true
      this.telosError = ''
      this.telosSaved = false
      try {
        const payload = buildTelosPayload(this.telosForm)
        await axios.post(generateUrl('/apps/learning/api/profile/telos'), payload)
        this.telosStored = JSON.stringify(payload)
        this.telosSaved = true
        await this.loadLearningProfile()
      } catch (e) {
        this.telosError = e?.response?.data?.error || t('learning', 'Failed to save learning profile')
      } finally {
        this.telosSaving = false
      }
    },
    onBotSoundsToggle(val) {
      this.form.botSoundsEnabled = val
      novaAudio.setEnabled(val)
    },
    onAnimationsEnabledChange(val) {
      this.form.animationsEnabled = !!val
      // Apply IMMEDIATELY for reactive feedback (avatar stops/starts without reload).
      // Persistence happens on Save-button click via the existing save() method.
      useA11yStore().setEnabled(this.form.animationsEnabled)
    },
    onSkinChange(option) {
      const id = (option && typeof option === 'object' && option.value) || option || 'nova'
      this.form.skinId = id
      // Apply IMMEDIATELY for reactive feedback (avatar swaps without reload).
      // Persistence happens on Save-button click via the existing save() method.
      useSkinStore().setSkin(id)
    },
    async save() {
      if (this.loadFailed) {
        return
      }
      this.saving = true
      this.error = ''
      this.saved = false
      try {
        await Promise.all([
          axios.put(generateUrl('/apps/learning/api/settings/personal'), {
            daily_challenge: this.form.dailyChallengeEnabled ? 'yes' : 'no',
            content_language: contentLanguageOrEmpty(this.form.contentLanguage),
            virtuprof_enabled: this.form.virtuProfEnabled ? 'yes' : 'no',
            notifications_enabled: this.form.notificationsEnabled ? 'yes' : 'no',
            fsrs_detailed_stats: this.form.fsrsDetailedStats ? 'yes' : 'no',
            animations_enabled: this.form.animationsEnabled ? 'yes' : 'no',
          }),
          axios.put(generateUrl('/apps/learning/api/virtuprof/preferences'), {
            ttsEnabled: this.form.virtuProfTtsEnabled,
            sttEnabled: this.form.virtuProfSttEnabled,
            botSoundsEnabled: this.form.botSoundsEnabled,
            voiceLang: VOICE_LANGUAGE_OPTIONS.some(option => option.value === this.form.virtuProfVoiceLang)
              ? this.form.virtuProfVoiceLang
              : 'de-DE',
            skin: this.form.skinId,
          }),
          // GitHub #99: own route, because savePersonal() has two mandatory parameters
          ...(this.userRole === 'instructor' && this.form.archiveConfirm !== this.archiveConfirmLoaded
            ? [axios.put(generateUrl('/apps/learning/api/settings/personal/archive-confirm'), { skip: !this.form.archiveConfirm })]
            : []),
        ])
        this.archiveConfirmLoaded = this.form.archiveConfirm
        this.saved = true
        this.$emit('content-language-changed', this.form.contentLanguage)
        this.$emit('virtuprof-enabled-changed', this.form.virtuProfEnabled)
        this.$emit('fsrs-detailed-stats-changed', this.form.fsrsDetailedStats)
        useOptionalVirtuProfStore()?.voiceSettingsChanged({
          ttsEnabled: this.form.virtuProfTtsEnabled,
          sttEnabled: this.form.virtuProfSttEnabled,
          voiceLang: this.form.virtuProfVoiceLang,
        })
      } catch (e) {
        this.error = t('learning', 'Failed to save settings')
      } finally {
        this.saving = false
      }
    },
  },
}
</script>

<style scoped>
.learning-settings-wrap {
  max-width: 760px;
  margin: 0;
  padding: 8px 0;
}

.loading {
  display: flex;
  align-items: center;
  gap: 8px;
  color: var(--color-text-maxcontrast);
}

.skin-picker-hint__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 8px;
}

.settings-form {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.field-row {
  display: grid;
  gap: 8px;
}

.field-row label {
  font-weight: 600;
}

.field-desc {
  margin: 0;
  color: var(--color-text-maxcontrast);
  font-size: 0.9em;
}

/* GitHub #55: Nextcloud core gives every input and select width: 130px; without a width of
   their own the fields stayed that narrow on the settings pages. */
.nc-input {
  width: 100%;
  max-width: 280px;
  box-sizing: border-box;
}

.nc-input--wide {
  max-width: none;
  width: 100%;
}

.nc-textarea--profile {
  box-sizing: border-box;
  min-height: 72px;
  width: 100%;
  max-width: 500px;
}

.actions {
  padding-top: 4px;
}

.section-divider {
  border: none;
  border-top: 1px solid var(--color-border);
  margin: 20px 0 16px;
}

.section-desc {
  color: var(--color-text-maxcontrast);
  margin: 0 0 12px;
  font-size: 0.9em;
}

#learning-profile {
  scroll-margin-block-start: 16px;
}

#learning-profile:focus-visible {
  outline: 2px solid var(--color-primary-element);
  outline-offset: 2px;
}

.profile-editor {
  border: 1px solid var(--color-border);
  border-radius: 12px;
  overflow-wrap: anywhere;
}

.profile-editor summary {
  display: list-item;
  padding: 12px 16px;
  cursor: pointer;
  font-weight: 600;
}

.profile-editor summary span {
  display: inline-block;
  margin-inline-start: 8px;
  color: var(--color-text-maxcontrast);
  font-weight: 400;
}

.profile-editor summary .profile-editor__draft {
  color: var(--color-main-text);
  font-weight: 600;
}

.profile-editor__body {
  display: flex;
  flex-direction: column;
  gap: 14px;
  padding: 0 12px 12px;
}

.profile-editor .actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.profile-editor .field-row {
  grid-template-columns: minmax(0, 1fr);
}

.profile-stats-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(140px, 100%), 1fr));
  gap: 12px;
}

.profile-stat-card {
  border: 1px solid var(--color-border);
  border-radius: 10px;
  padding: 14px;
  background: var(--color-main-background);
}

.profile-stat-label {
  display: block;
  color: var(--color-text-maxcontrast);
  font-size: 0.85em;
  margin-bottom: 6px;
}

.profile-stat-value {
  font-size: 1.5em;
  line-height: 1.1;
}

.profile-form-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
}

.field-row--full {
  grid-column: 1 / -1;
}

.weak-topics {
  display: grid;
  gap: 8px;
}

.export-data-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  padding: 14px 16px;
  border: 1px solid var(--color-border);
  border-radius: 12px;
  background: color-mix(in srgb, var(--color-main-background) 92%, var(--color-primary-element) 8%);
}

/* Fresh-eyes C4: the long description squeezed the button to "Export my d…"; the text gives way. */
.export-data-row > :first-child {
  flex: 1 1 auto;
  min-width: 0;
}

.export-data-row > :last-child {
  flex-shrink: 0;
}

.weak-topics-list {
  margin: 0;
  padding-inline-start: 18px;
  color: var(--color-text-maxcontrast);
}

.ics-url-row {
  display: flex;
  gap: 8px;
  align-items: center;
}

.ics-url-input {
  flex: 1;
  min-width: 0;
  font-size: 0.85em;
  cursor: pointer;
}

.regenerate-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  margin-top: 8px;
}

/* Phone gate: "Regenerate token" was squeezed to "Regenerate t…" by the hint next to it; the
   button keeps its width and the hint moves to the next line. */
.regenerate-row > .button-vue {
  flex-shrink: 0;
  max-width: 100%;
}

.regenerate-hint {
  flex: 1 1 12em;
  min-width: 0;
  font-size: 0.85em;
  color: var(--color-text-maxcontrast);
}

@media (max-width: 720px) {
  .profile-form-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .field-row--full {
    grid-column: auto;
  }

  .export-data-row {
    flex-direction: column;
    align-items: flex-start;
  }
}

.field-hint {
  display: block;
  margin-top: 4px;
  font-size: 12px;
  color: var(--color-text-maxcontrast);
  line-height: 1.4;
}

.data-transparency {
  margin-bottom: 16px;
  border: 1px solid var(--color-border);
  border-radius: 12px;
  overflow: hidden;
}

.data-transparency__toggle {
  padding: 12px 16px;
  cursor: pointer;
  font-weight: 600;
  font-size: 14px;
  color: var(--color-primary-element);
  background: var(--color-background-hover);
  list-style: none;
  display: flex;
  align-items: center;
  gap: 8px;
}

.data-transparency__toggle::before {
  content: '▸';
  transition: transform 0.2s;
}

.data-transparency[open] > .data-transparency__toggle::before {
  transform: rotate(90deg);
}

.data-transparency__toggle::-webkit-details-marker {
  display: none;
}

.data-transparency__body {
  padding: 12px 16px 16px;
}

.data-transparency__table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
  margin-bottom: 12px;
}

.data-transparency__table th {
  text-align: left;
  font-weight: 600;
  padding: 8px 10px;
  border-bottom: 2px solid var(--color-border);
  color: var(--color-text-maxcontrast);
  font-size: 12px;
  text-transform: uppercase;
  letter-spacing: 0.04em;
}

.data-transparency__table td {
  padding: 8px 10px;
  border-bottom: 1px solid var(--color-border);
  vertical-align: top;
  /* Nextcloud core sets td { white-space: nowrap }: the long cells ran ~2000 px wide */
  white-space: normal;
  overflow-wrap: break-word;
}

/* Phone gate: a wide table scrolls inside its own keyboard-focusable region. */
.table-scroll {
  max-width: 100%;
  overflow-x: auto;
  margin-bottom: 12px;
}

.table-scroll:focus-visible {
  outline: 2px solid var(--color-primary-element);
  outline-offset: -2px;
}

.table-scroll .data-transparency__table {
  margin-bottom: 0;
}

/* Phone gate: a button shows its whole label; where it has to shrink, the label wraps instead of
   being cut with an ellipsis (NcButton sets white-space: nowrap on its text). */
.learning-settings-wrap :deep(.button-vue__text) {
  white-space: normal;
  overflow-wrap: break-word;
  text-align: center;
}

.data-transparency__note {
  font-size: 12px;
  color: var(--color-text-maxcontrast);
  line-height: 1.5;
  margin: 0;
}

.chat-history-delete {
  margin-top: 12px;
}

.chat-history-delete__confirm {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.chat-history-delete__confirm p {
  flex-basis: 100%;
  margin: 0;
}

.chat-history-delete__result {
  margin: 8px 0 0;
}

.skin-option-row {
  display: inline-flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
}

.skin-option-row__label {
  flex: 1;
  min-width: 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
</style>
