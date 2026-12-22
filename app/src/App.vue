<template>
  <NcAppContent id="app-learning">
    <div class="app-shell" :class="{ 'app-shell--with-virtuprof': showVirtuProfDock }">
      <div class="app-main">
        <div class="app-content-header">
          <h2>{{ effectiveUserRole === 'student' ? t('learning', 'Learning') : t('learning', 'Learning - Spaced Repetition') }}</h2>
        </div>

        <!-- GitHub #34: the student view hides Manage, pool creation and import. It is
             persisted in localStorage, so it must stay visible and switchable from every page. -->
        <NcNoteCard v-if="studentViewActive" type="warning" class="student-view-banner">
          <div class="app-banner__body">
            <span>{{ studentViewBannerText }}</span>
            <NcButton variant="primary" class="student-view-banner__exit" @click="setStudentViewOverride(false)">
              {{ t('learning', 'Schüler-Ansicht beenden') }}
            </NcButton>
          </div>
        </NcNoteCard>

        <!-- GitHub #34: a failed role request used to fall back to the student view silently. -->
        <NcNoteCard v-if="roleLoadFailed" type="error" class="role-load-failed">
          <div class="app-banner__body">
            <span>{{ t('learning', 'Deine Rolle konnte nicht geladen werden. Die App zeigt deshalb die Ansicht für Lernende, ohne Pool-Erstellung und Kursverwaltung. Eigene Pools und Pools, die mit Schreibrecht mit dir geteilt wurden, kannst du weiter verwalten.') }}</span>
            <NcButton variant="secondary" @click="fetchRole">
              {{ t('learning', 'Erneut versuchen') }}
            </NcButton>
          </div>
        </NcNoteCard>

        <!-- GitHub #82: the address named no view of the app (a mistyped or outdated link); the
             start view opens and says why. role="status": a screen reader reads it out. -->
        <div v-if="unknownLinkNotice" role="status" class="unknown-link" data-test="unknown-link">
          <NcNoteCard type="info">
            <div class="app-banner__body">
              <span>{{ t('learning', 'Diese Adresse gibt es in Learning nicht. Du siehst deshalb die Startansicht.') }}</span>
              <NcButton variant="tertiary" data-test="unknown-link-close" @click="unknownLinkNotice = false">
                {{ t('learning', 'Meldung schließen') }}
              </NcButton>
            </div>
          </NcNoteCard>
        </div>

        <!-- Top-level navigation -->
        <div class="main-nav" role="tablist" @keydown="handleTablistKeydown">
          <button
            v-if="effectiveUserRole === 'student'"
            :class="['main-nav-btn', { active: mainView === 'dashboard' }]"
            role="tab"
            :aria-selected="mainView === 'dashboard' ? 'true' : 'false'"
            @click="switchMainView('dashboard')"
          >
            {{ t('learning', 'Heute') }}
          </button>
          <button
            :class="['main-nav-btn', { active: mainView === 'courses' }]"
            role="tab"
            :aria-selected="mainView === 'courses' ? 'true' : 'false'"
            @click="switchMainView('courses')"
          >
            {{ t('learning', 'Kurse') }}
          </button>
          <button
            v-if="effectiveUserRole === 'student' || userRole === 'instructor'"
            :class="['main-nav-btn', { active: mainView === 'pools' }]"
            role="tab"
            :aria-selected="mainView === 'pools' ? 'true' : 'false'"
            @click="switchMainView('pools')"
          >
            {{ t('learning', 'Pools') }}
          </button>
          <!-- Fresh-eyes review (GitHub #36): with AI off the ExplainBot page only said that the chat
            is off. The tab waits for VirtuProf's state, which carries whether AI is available. -->
          <button
            v-if="effectiveUserRole === 'student' && showVirtuProfDock && virtuProfAiEnabled"
            :class="['main-nav-btn', { active: mainView === 'virtuprof-fullscreen' }]"
            role="tab"
            :aria-selected="mainView === 'virtuprof-fullscreen' ? 'true' : 'false'"
            @click="switchMainView('virtuprof-fullscreen')"
          >
            {{ t('learning', 'Erklärbot') }}
          </button>
          <button
            v-if="effectiveUserRole === 'student'"
            :class="['main-nav-btn', { active: mainView === 'skillmap' }]"
            role="tab"
            :aria-selected="mainView === 'skillmap' ? 'true' : 'false'"
            @click="switchMainView('skillmap')"
          >
            {{ t('learning', 'Skill-Map') }}
          </button>
          <button
            :class="['main-nav-btn', { active: mainView === 'settings' }]"
            role="tab"
            :aria-selected="mainView === 'settings' ? 'true' : 'false'"
            @click="switchMainView('settings')"
          >
            {{ t('learning', 'Einstellungen') }}
          </button>
        </div>

        <router-view v-slot="{ route }">
          <!-- ==================== DASHBOARD VIEW (Student) ==================== -->
          <template v-if="route && route.name === 'dashboard'">
            <!-- GitHub #36: only once the personal settings are in. gamificationEnabled starts as
              true, so a reload of "Heute" mounted the daily challenge (and its request) and
              flashed streak and level before the switch arrived. -->
            <StudentDashboard
              v-if="appInitialized"
              :tools-available="enabledTools.length > 0"
              :enabled-tools="enabledTools"
              :gamification-enabled="gamificationEnabled"
              :focus-section="String(route.query?.section || '')"
              @openSmartQueue="openSmartQueue"
              @openRemediation="openRemediation"
              @openCourseTools="openToolsOfCourse"
              @switchView="switchMainView"
            />
          </template>

          <!-- ==================== POOLS VIEW ==================== -->
          <template v-else-if="route && route.name === 'pools'">
            <SmartQueue
              v-if="currentView === 'smartQueue'"
              :mode="smartQueueMode"
              :from-today="smartQueueFromDashboard"
              :contentLanguage="contentLanguage"
              @back="leaveSmartQueue"
            />

            <AbenteuerMode
              v-else-if="currentView === 'abenteuer'"
              :contentLanguage="contentLanguage"
              :initial-coop-mode="adventureRoute.coop"
              :initial-coop-code="adventureRoute.code"
              @back="backToPools"
            />

            <!-- GitHub #82: a link to a pool (search result, bookmark) that is gone or not shared, or to
                 the adventure on a server without gamification. Before, the pool case showed the
                 plain pool list without a word: the error was only rendered inside an open pool. -->
            <DeadLinkNotice
              v-else-if="currentView === 'pools' && poolLinkState === 'unavailable'"
              :title="t('learning', 'Dieser Pool ist nicht verfügbar')"
              :text="t('learning', 'Der Link führt zu einem Pool, den es nicht (mehr) gibt oder der nicht (mehr) mit dir geteilt ist.')"
              :hint="t('learning', 'Wenn du ihn brauchst, frag die Person, die ihn erstellt hat, oder deine Kursleitung.')"
              :primary-label="t('learning', 'Zurück zu den Pools')"
              @primary="leavePoolLink"
            />
            <DeadLinkNotice
              v-else-if="currentView === 'pools' && poolLinkState === 'failed'"
              :title="t('learning', 'Pool konnte nicht geöffnet werden')"
              :text="t('learning', 'Bitte versuch es gleich noch einmal.')"
              :primary-label="t('learning', 'Erneut versuchen')"
              :secondary-label="t('learning', 'Zurück zu den Pools')"
              @primary="openPoolFromRoute(poolLinkId)"
              @secondary="leavePoolLink"
            />
            <DeadLinkNotice
              v-else-if="currentView === 'pools' && poolLinkState === 'adventure-off'"
              :title="t('learning', 'Das Abenteuer ist hier ausgeschaltet')"
              :text="t('learning', 'Auf diesem Server ist Gamification ausgeschaltet, deshalb gibt es den Abenteuer-Modus hier nicht.')"
              :primary-label="t('learning', 'Zurück zu den Pools')"
              @primary="leavePoolLink"
            />

            <PoolList
              v-else-if="currentView === 'pools'"
              ref="poolList"
              :userRole="effectiveUserRole"
              :instructor-group="roleGroup"
              :student-view-active="studentViewActive"
              :role-load-failed="roleLoadFailed"
              :gamification-enabled="gamificationEnabled"
              :initial-tab="poolListTab"
              @tabChange="poolListTab = $event"
              @selectPool="selectPool"
              @openSmartQueue="openSmartQueue"
              @openRemediation="openRemediation"
            />

            <div v-else-if="currentView === 'questions'" class="pool-view">
              <div class="pool-view-header">
                <NcButton variant="tertiary" @click="leavePool" :aria-label="poolFromCourse ? t('learning', '← Zurück zum Kurs') : t('learning', 'Zurück zu Pools')">
                  {{ poolFromCourse ? t('learning', '← Zurück zum Kurs') : t('learning', '← Zurück zu Pools') }}
                </NcButton>
                <h3 class="pool-title">{{ selectedPool.name }}</h3>
              </div>

              <!-- Read-only banner for shared pools -->
              <NcNoteCard v-if="poolPermission === 'read'" type="info">
                <!-- Fresh-eyes C4: two lines, not one run-on sentence ("(view only) To change …"). -->
                <p class="pool-readonly-note">{{ t('learning', 'Dieser Pool wurde mit dir geteilt (nur Ansicht)') }}</p>
                <!-- Fresh-eyes C3 (#69): an instructor reading a course pool did not learn how to get
                  the edit right; pool shares can carry it ("edit"). -->
                <p v-if="userRole === 'instructor' && !studentViewActive" class="pool-readonly-note">
                  {{ t('learning', 'Um Fragen zu ändern, bitte die Person, der der Pool gehört, ihn mit dir zum Bearbeiten zu teilen.') }}
                </p>
              </NcNoteCard>

              <!-- GitHub #46: whoever may edit the pool works in Manage; the learner modes are one
                   switch away (remembered per browser), so they can still try the pool out. -->
              <div v-if="canManagePool" class="pool-practise-switch">
                <NcCheckboxRadioSwitch
                  type="switch"
                  :model-value="poolPractise"
                  @update:model-value="setPoolPractise"
                >
                  {{ t('learning', 'Als Lernende üben') }}
                </NcCheckboxRadioSwitch>
              </div>

              <div class="mode-selector lnc-tablist" role="tablist" @keydown="handleTablistKeydown">
                <button
                  v-for="m in filteredModes"
                  :key="m.id"
                  @click="setMode(m.id)"
                  :class="['mode-btn', 'lnc-tab', { active: mode === m.id }]"
                  role="tab"
                  :aria-selected="mode === m.id ? 'true' : 'false'"
                >
                  {{ m.label }}
                </button>
              </div>
              <p v-if="modeDescriptions[mode]" class="mode-description">{{ modeDescriptions[mode] }}</p>

              <!-- Error banner -->
              <NcNoteCard v-if="error" type="error">
                {{ error }}
                <template #icon>
                  <span></span>
                </template>
              </NcNoteCard>

              <TrainingMode
                v-if="mode === 'train'"
                :poolId="selectedPool.id"
                :totalQuestions="questionCount"
                :contentLanguage="contentLanguage"
                :can-manage="canManagePool"
                :has-simulator-questions="pbqQuestionCount > 0"
                @back="leavePool"
                @manage="setMode('manage')"
              />

              <LeitnerMode
                v-else-if="mode === 'leitner'"
                :poolId="selectedPool.id"
                :contentLanguage="contentLanguage"
                :fsrsDetailedStats="fsrsDetailedStats"
                @back="setMode(defaultPoolMode)"
              />

              <ExamMode
                v-else-if="mode === 'exam'"
                :poolId="selectedPool.id"
                :totalQuestions="questionCount"
                :contentLanguage="contentLanguage"
                :pool-name="selectedPool.name || ''"
                :gamification-enabled="gamificationEnabled"
                @back="setMode(defaultPoolMode)"
              />

              <template v-else-if="mode === 'gameshow'">
                <ArenaSelector
                  v-if="arenaSubMode === null"
                  @select-mode="onArenaSelectMode"
                />
                <DuelMode
                  v-else-if="arenaSubMode === 'duel'"
                  :initialPoolId="selectedPool.id"
                  :contentLanguage="contentLanguage"
                  @back="arenaSubMode = null"
                />
                <GameshowMode
                  v-else-if="arenaSubMode === 'sprint'"
                  :initialPoolId="selectedPool.id"
                  :contentLanguage="contentLanguage"
                  :mode="'sprint'"
                  @back="arenaSubMode = null"
                />
                <GameshowMode
                  v-else-if="arenaSubMode === 'elimination'"
                  :initialPoolId="selectedPool.id"
                  :contentLanguage="contentLanguage"
                  :mode="'elimination'"
                  @back="arenaSubMode = null"
                />
                <AbenteuerMode
                  v-else-if="arenaSubMode === 'abenteuer'"
                  :contentLanguage="contentLanguage"
                  @back="arenaSubMode = null"
                />
              </template>

              <AnalyticsDashboard
                v-else-if="mode === 'stats'"
                :poolId="selectedPool.id"
                :gamification-enabled="gamificationEnabled"
                :back-label="defaultPoolModeLabel"
                :student-view-active="studentViewActive"
                @back="setMode(defaultPoolMode)"
                @basis="poolStatsBasis = $event"
              />

              <QuestionList
                v-else-if="mode === 'manage'"
                :poolId="selectedPool.id"
                :poolName="selectedPool.name"
                :readonly="poolPermission === 'read'"
                :focusQuestionId="poolFocusQuestionId"
                @focus-done="poolFocusQuestionId = null"
                @back="leavePool"
              />
            </div>
          </template>

          <!-- ==================== SETTINGS VIEW ==================== -->
          <template v-else-if="route && route.name === 'settings'">
            <!-- Nextcloud administrator: sub-tabs for Kurs-Verwaltung (the admin settings) + Meine Einstellungen.
                 Persona sweep (#36): an instructor who is not an admin got the admin page, every request 403. -->
            <template v-if="effectiveUserRole !== 'student' && isNextcloudAdmin">
              <div class="course-sub-nav lnc-tablist" role="tablist" @keydown="handleTablistKeydown">
                <button
                  :class="['mode-btn', 'lnc-tab', { active: settingsSubTab === 'admin' }]"
                  role="tab"
                  :aria-selected="settingsSubTab === 'admin' ? 'true' : 'false'"
                  @click="settingsSubTab = 'admin'"
                >
                  {{ t('learning', 'Kurs-Verwaltung') }}
                </button>
                <button
                  :class="['mode-btn', 'lnc-tab', { active: settingsSubTab === 'personal' }]"
                  role="tab"
                  :aria-selected="settingsSubTab === 'personal' ? 'true' : 'false'"
                  @click="settingsSubTab = 'personal'"
                >
                  {{ t('learning', 'Meine Einstellungen') }}
                </button>
              </div>
              <AdminSettings v-if="settingsSubTab === 'admin'" @switches-saved="applyAdminSwitches" />
              <PersonalSettings
                v-else
                :user-role="userRole"
                :student-view-override="studentViewOverride"
                @content-language-changed="updateContentLanguage"
                @virtuprof-enabled-changed="updateVirtuProfEnabled"
                @fsrs-detailed-stats-changed="updateFsrsDetailedStats"
                can-restart-onboarding
                @restart-onboarding="restartOnboarding"
                @student-view-override-changed="setStudentViewOverride" />
            </template>
            <!-- Student and non-admin instructor: only PersonalSettings, no sub-tabs -->
            <!-- GitHub #34: this branch also renders for an instructor in the student view; without
                 the role and the override the switch to leave that view was not shown at all. -->
            <PersonalSettings
              v-else
              :user-role="userRole"
              :student-view-override="studentViewOverride"
              @content-language-changed="updateContentLanguage"
              @virtuprof-enabled-changed="updateVirtuProfEnabled"
              @fsrs-detailed-stats-changed="updateFsrsDetailedStats"
              can-restart-onboarding
              @restart-onboarding="restartOnboarding"
              @student-view-override-changed="setStudentViewOverride" />
          </template>

          <!-- ==================== COURSES VIEW ==================== -->
          <template v-else-if="route && (route.name === 'courses' || route.name === 'course-tab')">
            <!-- Instructor sub-navigation: List | Dashboard -->
            <div v-if="effectiveUserRole === 'instructor' && !selectedCourse" class="course-sub-nav lnc-tablist" role="tablist" @keydown="handleTablistKeydown">
              <button
                :class="['mode-btn', 'lnc-tab', { active: courseView === 'list' }]"
                role="tab"
                :aria-selected="courseView === 'list' ? 'true' : 'false'"
                @click="courseView = 'list'"
              >
                {{ t('learning', 'Kursliste') }}
              </button>
              <button
                :class="['mode-btn', 'lnc-tab', { active: courseView === 'dashboard' }]"
                role="tab"
                :aria-selected="courseView === 'dashboard' ? 'true' : 'false'"
                @click="courseView = 'dashboard'"
              >
                {{ t('learning', 'Dashboard') }}
              </button>
            </div>

            <InstructorDashboard
              v-if="effectiveUserRole === 'instructor' && !selectedCourse && courseView === 'dashboard'"
              @selectCourse="selectCourse"
            />

            <!-- GitHub #35: the course views get the effective role and the student-view flag like
                 every other view; inside a course only the membership plus that flag gate the tabs. -->
            <CourseList
              v-else-if="!selectedCourse"
              :userRole="effectiveUserRole"
              :student-view-active="studentViewActive"
              @selectCourse="selectCourse"
            />

            <StudentDetail
              v-else-if="selectedStudent"
              :courseId="selectedStudent.courseId"
              :studentId="selectedStudent.userId"
              :gamification-enabled="gamificationEnabled"
              @back="selectedStudent = null"
            />

            <CourseDetail
              v-else
              :courseId="selectedCourse.id"
              :userRole="effectiveUserRole"
              :student-view-active="studentViewActive"
              :contentLanguage="contentLanguage"
              :fsrsDetailedStats="fsrsDetailedStats"
              :gamification-enabled="gamificationEnabled"
              :presetDuelCode="pendingVirtuProfDuel.courseId === selectedCourse.id ? pendingVirtuProfDuel.duelCode : ''"
              @back="backToCourseList"
              @openPool="openPoolFromCourse"
              @open-tool="openCourseTool"
              @clearPresetDuel="clearVirtuProfDuel"
              @selectStudent="selectStudent"
            />

            <!-- Team-lead compliance dashboard: self-hides via myTeamLeadScopes when user leads no group -->
            <TeamLeadDashboard v-if="!selectedCourse && !selectedStudent" />
          </template>

          <!-- ==================== WERKZEUGE VIEW ==================== -->
          <template v-else-if="route && route.name === 'tools'">
            <!-- GitHub #35: with the course's tools switched off there is nothing to call available. -->
            <NcNoteCard v-if="selectedCourse && visibleToolsTabs.length" type="info" class="tools-course-note">
              {{ t('learning', 'Diese Werkzeuge sind auch im Kurs "{title}" verfügbar.', { title: selectedCourse.title || t('learning', 'Kurs') }) }}
            </NcNoteCard>
            <NcNoteCard v-else-if="selectedCourse" type="info" class="tools-course-empty">
              {{ t('learning', 'Im Kurs "{title}" sind keine Werkzeuge freigeschaltet.', { title: selectedCourse.title || t('learning', 'Kurs') }) }}
            </NcNoteCard>
            <div v-if="visibleToolsTabs.length" class="sim-nav" role="tablist" @keydown="handleTablistKeydown">
              <button
                v-for="tab in visibleToolsTabs"
                :key="tab.id"
                :class="['sim-nav__item', { 'sim-nav__item--active': toolsView === tab.id }]"
                role="tab"
                :aria-selected="toolsView === tab.id ? 'true' : 'false'"
                :aria-label="tab.label"
                @click="toolsView = tab.id"
              >
                <span class="sim-nav__icon" aria-hidden="true">{{ tab.icon }}</span>
                <span class="sim-nav__label">{{ tab.shortLabel }}</span>
              </button>
            </div>

            <SubnetCalculator v-if="toolsView === 'subnet'" />
            <DnsResolver v-else-if="toolsView === 'dns'" />
            <FirewallBuilder v-else-if="toolsView === 'firewall'" />
            <PortScanner v-else-if="toolsView === 'portscan'" />
            <RoutingTable v-else-if="toolsView === 'routing'" />
            <NatTable v-else-if="toolsView === 'nat'" />
            <WiresharkLite v-else-if="toolsView === 'wireshark'" />
            <AuthFlowSimulator v-else-if="toolsView === 'authflow'" />
          </template>

          <!-- ==================== SKILL-MAP VIEW ==================== -->
          <template v-else-if="route && route.name === 'skill-map'">
            <SkillMap @openPool="openPoolFromSkillMap" />
          </template>

          <template v-else-if="route && route.name === 'virtuprof'">
            <div class="virtuprof-fullscreen-view" />
          </template>
        </router-view>
      </div>

      <aside v-if="showVirtuProfDock" class="app-virtuprof-dock" aria-label="VirtuProf">
        <VirtuProf
          ref="virtuprof"
          :enabled="virtuProfEnabled"
          :user-role="userRole"
          :gamification-enabled="gamificationEnabled"
          :fullscreen-active="mainView === 'virtuprof-fullscreen'"
          @open-duel="openVirtuProfDuel"
          @open-fullscreen="openVirtuProfFullscreen"
          @close-fullscreen="closeVirtuProfFullscreen"
          @ready="triggerInitialVirtuProfHints"
          @enabled-change="handleVirtuProfEnabledChange"
          @admin-disabled="applyAdminSwitches({ virtuProfAvailable: false, onboardingEnabled })"
          @ai-enabled-change="handleVirtuProfAiChange" />
      </aside>

      <OnboardingRedesign
        v-if="showOnboarding"
        :gamification-enabled="gamificationEnabled"
        :user-role="onboardingTourRole"
        :virtuprof-available="virtuProfAvailable"
        :replay="onboardingReplay"
        @done="onOnboardingDone" />

      <OnboardingIntro
        v-if="showInstructorOnboarding && !showOnboarding"
        role="instructor"
        :virtuprof-available="virtuProfAvailable"
        @done="onInstructorOnboardingDone" />
    </div>
  </NcAppContent>
</template>

<script>
import NcAppContent from '@nextcloud/vue/components/NcAppContent';
import NcButton from '@nextcloud/vue/components/NcButton';
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard';
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch';
import PoolList from './components/PoolList.vue';
import DeadLinkNotice from './components/DeadLinkNotice.vue';
import { cameFromUnknownPath } from './utils/unknownPath.js';
import QuestionList from './components/QuestionList.vue';
import TrainingMode from './components/TrainingMode.vue';
import LeitnerMode from './components/LeitnerMode.vue';
import ExamMode from './components/ExamMode.vue';
import AnalyticsDashboard from './components/AnalyticsDashboard.vue';
import CourseList from './components/CourseList.vue';
import CourseDetail from './components/CourseDetail.vue';
import StudentDetail from './components/StudentDetail.vue';
import InstructorDashboard from './components/InstructorDashboard.vue';
import SmartQueue from './components/SmartQueue.vue';
import { getCurrentUser } from '@nextcloud/auth';
import AdminSettings from './components/AdminSettings.vue';
import PersonalSettings from './components/PersonalSettings.vue';
import { LEARNING_PROFILE_SECTION } from './utils/telosProfile.js';
import { contentLanguageOrEmpty } from './utils/contentLanguages.js';
import { isNoticeCourse } from './utils/courseView.js';
import GameshowMode from './components/GameshowMode.vue';
import DuelMode from './components/DuelMode.vue';
import ArenaSelector from './components/ArenaSelector.vue';
import AbenteuerMode from './components/AbenteuerMode.vue';
import SubnetCalculator from './components/SubnetCalculator.vue';
import DnsResolver from './components/DnsResolver.vue';
import FirewallBuilder from './components/FirewallBuilder.vue';
import PortScanner from './components/PortScanner.vue';
import RoutingTable from './components/RoutingTable.vue';
import NatTable from './components/NatTable.vue';
import WiresharkLite from './components/WiresharkLite.vue';
import AuthFlowSimulator from './components/AuthFlowSimulator.vue';
import OnboardingIntro from './components/OnboardingIntro.vue';
import OnboardingRedesign from './components/OnboardingRedesign.vue';
import {
  currentOnboardingUid,
  hasSeenOnboarding,
  onboardingSeenKey,
  shouldShowInstructorIntro,
} from './utils/onboardingGate.js';
import SkillMap from './components/SkillMap.vue';
import StudentDashboard from './components/StudentDashboard.vue';
import TeamLeadDashboard from './components/TeamLeadDashboard.vue';
import { ALL_TOOL_IDS, TOOL_CATALOG, courseToolIds } from './utils/toolCatalog.js';
import axios from '@nextcloud/axios';
import { generateUrl } from '@nextcloud/router';
import { useOptionalCourseStore } from './stores/courseStore.js';
import { defineAsyncComponent } from 'vue';
import { useOptionalVirtuProfStore } from './stores/virtuProfStore.js';
import { useOptionalA11yStore } from './stores/a11yStore.js';
import { useOptionalQuestionMediaPrefsStore } from './stores/questionMediaPrefsStore.js';
import { setCelebrationGate } from './confetti.js';
import { moveTablistFocus } from './utils/tablistKeydown.js';

// GitHub #46: the pool window's learner modes, hidden for editors behind the practise switch.
const LEARNER_POOL_MODES = ['train', 'leitner', 'exam', 'gameshow'];
// Per Nextcloud account, like the onboarding keys: a shared browser must not hand one account's
// switch to the next.
const poolPractiseKey = () => `learning:pool-practise:${currentOnboardingUid()}`;

const VirtuProf = defineAsyncComponent(() => import('./components/VirtuProf.vue'));

export default {
  name: 'App',
  components: {
    NcAppContent,
    NcButton,
    NcNoteCard,
    NcCheckboxRadioSwitch,
    DeadLinkNotice,
    PoolList,
    QuestionList,
    TrainingMode,
    LeitnerMode,
    ExamMode,
    AnalyticsDashboard,
    CourseList,
    CourseDetail,
    StudentDetail,
    InstructorDashboard,
    SmartQueue,
    GameshowMode,
    DuelMode,
    ArenaSelector,
    AdminSettings,
    PersonalSettings,
    VirtuProf,
    AbenteuerMode,
    SubnetCalculator,
    DnsResolver,
    FirewallBuilder,
    PortScanner,
    RoutingTable,
    NatTable,
    WiresharkLite,
    AuthFlowSimulator,
    OnboardingIntro,
    OnboardingRedesign,
    SkillMap,
    StudentDashboard,
    TeamLeadDashboard,
  },
  data() {
    return {
      // Top-level navigation
      mainView: 'courses',
      userRole: 'student',
      // Instructor group name from /api/role, named in the "ask your admin" note (GitHub #34).
      roleGroup: '',
      roleLoadFailed: false,
      // Issue #10: NC-admins are auto-classified as instructors. This client-side
      // override lets a self-hosting admin/instructor flip into the student view
      // without juggling accounts. Persisted in localStorage.
      studentViewOverride: false,

      // Pools view state
      currentView: 'pools',
      smartQueueMode: 'queue',
      // The queue was started on "Today" (route dashboard) and leads back there, not to the pools.
      smartQueueFromDashboard: false,
      // The pool list's tab; the list unmounts while a pool is open.
      poolListTab: '',
      selectedPool: null,
      mode: 'train',
      arenaSubMode: null,
      questionCount: 0,
      // GitHub #46: interactive simulations (question_type 'pbq') in the open pool.
      pbqQuestionCount: 0,
      poolPermission: 'owner',
      // GitHub #98: the question the pool search opened; QuestionList scrolls to it and clears it.
      poolFocusQuestionId: null,
      // GitHub #46: a pool editor's switch "practise as learner" (localStorage, per browser).
      poolPractise: false,
      error: null,
      // GitHub #82: a pool link that led nowhere: '', 'unavailable', 'failed' or 'adventure-off'
      poolLinkState: '',
      poolLinkId: 0,
      // GitHub #82: the app was opened through an address it does not know
      unknownLinkNotice: false,
      poolFromCourse: false,
      poolFromCourseObj: null,

      // Courses view state
      selectedCourse: null,
      selectedStudent: null,
      courseView: 'list',
      courseTab: 'training',
      settingsSubTab: 'admin',
      toolsView: 'subnet',
      previousMainView: 'courses',
      enabledTools: [...ALL_TOOL_IDS],
      contentLanguage: '',
      // GitHub #36: the admin's global gamification switch (GET /api/settings/personal). The one
      // copy in the frontend, handed down as a prop. Unknown counts as on, the old behaviour.
      gamificationEnabled: true,
      fsrsDetailedStats: false,
      virtuProfEnabled: true,
      // GitHub #104: the admin's switches (GET /api/settings/personal). virtuProfEnabled above is
      // the user's own choice; the assistant shows only when both are on. Unknown counts as on,
      // the old behaviour — the server refuses the chat on its own when the admin switched it off.
      virtuProfAvailable: true,
      onboardingEnabled: true,
      // GitHub #104: the introduction reopened from the personal settings ("Einführung erneut
      // zeigen") rather than shown on a first visit.
      onboardingReplay: false,
      // Whether the admin's AI is available (VirtuProf's GET /api/virtuprof/state). Until VirtuProf
      // has said so the ExplainBot tab stays hidden: off is the safe side for a chat (GitHub #36).
      virtuProfAiEnabled: false,
      appInitialized: false,
      initialVirtuProfHintsTriggered: false,
      pendingVirtuProfDuel: {
        courseId: null,
        duelCode: '',
      },
      adventureRoute: {
        coop: false,
        code: '',
      },
      showOnboarding: false,
      onboardingAcknowledged: false,
      showInstructorOnboarding: false,
      // GitHub #68: what the open pool's statistics show ('leitner' | 'answers').
      poolStatsBasis: 'leitner',
    };
  },
  computed: {
    effectiveUserRole() {
      return this.studentViewOverride && this.userRole === 'instructor' ? 'student' : this.userRole;
    },
    // An instructor who switched to the student view (a real student never is in it).
    // The administration settings are admin-only on the server (SettingsController); the
    // session's own flag decides whether their tab is offered.
    isNextcloudAdmin() {
      return getCurrentUser()?.isAdmin === true;
    },
    studentViewActive() {
      return this.studentViewOverride && this.userRole === 'instructor';
    },
    // GitHub #35: inside a course the banner says what the view does there. One banner, one exit.
    studentViewBannerText() {
      const inCourse = !!this.selectedCourse && ['courses', 'course-tab'].includes(this.$route?.name);
      return inCourse
        ? t('learning', 'Schüler-Ansicht aktiv: Du siehst diesen Kurs so, wie Lernende ihn sehen. Verwaltung und Lehrkraft-Bereiche sind ausgeblendet. Das ist nur eine Vorschau, deine Rechte im Kurs bleiben unverändert.')
        : t('learning', 'Schüler-Ansicht aktiv: Du siehst die App so wie Lernende. Verwalten, Pool-Erstellung und Import sind ausgeblendet.');
    },
    // May add questions to the open pool: its owner or an edit share, whatever the role — the
    // same rule as the backend (canEditPool), which has no instructor gate (GitHub #34). The
    // student view hides it anyway: it shows the app as learners see it.
    canManagePool() {
      return !this.studentViewActive && (this.poolPermission === 'owner' || this.poolPermission === 'edit');
    },
    modes() {
      return [
        { id: 'train', label: t('learning', 'Training') },
        { id: 'leitner', label: t('learning', 'Leitner') },
        { id: 'exam', label: t('learning', 'Prüfung') },
        // GitHub #46: Arena (Duel, Gameshow) is a game mode, gone with gamification off.
        ...(this.gamificationEnabled !== false ? [{ id: 'gameshow', label: t('learning', 'Arena') }] : []),
        { id: 'stats', label: t('learning', 'Statistik') },
        { id: 'manage', label: this.poolPermission === 'read' ? t('learning', 'Fragen ansehen') : t('learning', 'Verwalten') }
      ];
    },
    // GitHub #46: the tab an open pool starts on, and where a closed or hidden tab falls back to.
    defaultPoolMode() {
      return this.canManagePool ? 'manage' : 'train';
    },
    // GitHub #68: the statistics' back button names where it leads.
    defaultPoolModeLabel() {
      return this.modes.find((m) => m.id === this.defaultPoolMode)?.label || '';
    },
    filteredModes() {
      if (this.canManagePool) {
        // GitHub #46: an editor opened the pool in Training, a mode meant for learners. Manage
        // comes first; Training, Leitner, Exam (and Arena) only behind the practise switch.
        // Statistics stays an instructor view, as below for students.
        const order = ['manage'];
        if (this.effectiveUserRole !== 'student') {
          order.push('stats');
        }
        if (this.poolPractise) {
          order.push(...LEARNER_POOL_MODES);
        }
        return order
          .map((id) => this.modes.find((m) => m.id === id))
          .filter(Boolean);
      }
      if (this.effectiveUserRole === 'student') {
        // Manage only where the student may edit: the read-only "view questions" variant would
        // show a read share's answer keys. Statistics is the instructor's own learning stats;
        // students have their dashboard.
        const allowed = ['train', 'leitner', 'exam', 'gameshow'];
        if (this.canManagePool) {
          allowed.push('manage');
        }
        return this.modes.filter(m => allowed.includes(m.id));
      }
      return this.modes;
    },
    // GitHub #104: the tour follows the server's role. The server knows instructors and students;
    // a Nextcloud admin gets the admin deck (settings, users), as the removed role step offered.
    onboardingTourRole() {
      return this.isNextcloudAdmin ? 'admin' : this.userRole;
    },
    showVirtuProfDock() {
      return this.appInitialized && this.virtuProfAvailable && this.virtuProfEnabled;
    },
    toolsTabs() {
      // Same rule as the course view (Codeberg #7): an empty course selection means no tools,
      // and so does the course's master switch (GitHub #35).
      const enabled = courseToolIds(this.selectedCourse, this.enabledTools);
      return TOOL_CATALOG
        .map((tool) => ({
          id: tool.id,
          label: t('learning', tool.labelKey),
          shortLabel: t('learning', tool.shortLabelKey),
          icon: tool.icon,
          disabled: !enabled.includes(tool.id),
        }));
    },
    visibleToolsTabs() {
      return this.toolsTabs.filter(t => !t.disabled);
    },
    modeDescriptions() {
      return {
        train: t('learning', 'Schnelles Quiz — teste dein Wissen mit zufälligen Fragen.'),
        leitner: t('learning', 'Spaced Repetition — schwierige Fragen kommen häufiger. 5 Boxen, Schritt für Schritt.'),
        exam: t('learning', 'Prüfungsmodus — kein Feedback bis zum Ende.'),
        gameshow: t('learning', 'Arena mit Duell, Sprint oder Elimination.'),
        // GitHub #68: a pool only in courses without Leitner shows answers, not boxes.
        stats: this.poolStatsBasis === 'answers'
          ? t('learning', 'Antwortstatistik der Lernenden und die schwierigsten Fragen dieses Pools.')
          : t('learning', 'Lernstatistiken und Box-Verteilung für diesen Pool.'),
        // Fresh-eyes C5: a view-only share reads the questions; "add, edit, delete" promised more
        manage: this.poolPermission === 'read'
          ? t('learning', 'Die Fragen dieses Pools ansehen. Ändern kann sie nur, wer den Pool besitzt oder zum Bearbeiten geteilt bekommen hat.')
          : t('learning', 'Fragen hinzufügen, bearbeiten, löschen und importieren.'),
      };
    },
  },
  async created() {
    // Fresh-eyes review (GitHub #36): no confetti with gamification off or "Ruhige Darstellung" on.
    setCelebrationGate(() => this.gamificationEnabled !== false
      && useOptionalA11yStore()?.animationsEnabled !== false);
    // Issue #10: hydrate student-view override before role fetch so the initial
    // render is consistent with the user's last choice (admins/instructors only).
    try {
      this.studentViewOverride = typeof window !== 'undefined'
        && window.localStorage?.getItem('learning:view-as-student') === 'yes';
    } catch (_e) {
      this.studentViewOverride = false;
    }
    try {
      this.poolPractise = typeof window !== 'undefined'
        && window.localStorage?.getItem(poolPractiseKey()) === 'yes';
    } catch (_e) {
      this.poolPractise = false;
    }
    const courseStore = useOptionalCourseStore();
    if (courseStore) {
      this._courseTabUnwatch = this.$watch(
        () => courseStore.currentTab,
        (tabId) => {
          if (!tabId || tabId === this.courseTab) {
            return;
          }
          this.courseTab = tabId;
          this.emitViewGuide();
        },
        { immediate: true }
      );
    }
    await Promise.all([this.fetchRole(), this.fetchPersonalSettings(), this.fetchEnabledTools()]);
    this.appInitialized = true;
    this.checkOnboarding();
    this.checkInstructorOnboarding();
    // GitHub #104: "Einführung erneut zeigen" on Nextcloud's own settings page links here.
    try {
      // Only for someone who has had the first run: a new user keeps the full introduction
      // (profile, starter pool) that checkOnboarding() has just opened.
      if (!this.showOnboarding && new URLSearchParams(window.location.search).get('intro') === 'replay') {
        this.restartOnboarding();
      }
    } catch (_e) {
      // no window.location outside a browser
    }
    const openedAdventureRoute = this.applyInitialAdventureRoute();
    if (!openedAdventureRoute) {
      if (this.$route?.name === 'home') {
        this.noteUnknownPath(this.$route);
        this.navigateToDefaultRoute(true);
      } else {
        this.applyRouteState(this.$route);
      }
    }
    this.$nextTick(() => {
      this.emitVirtuProfContext();
    });
  },
  beforeUnmount() {
    if (typeof this._courseTabUnwatch === 'function') {
      this._courseTabUnwatch();
      this._courseTabUnwatch = null;
    }
  },
  watch: {
    $route(route) {
      this.applyRouteState(route);
    },
    // GitHub #104: views that hand work to the assistant (TrainingMode, DuelMode) read this
    showVirtuProfDock: {
      immediate: true,
      handler() {
        useOptionalVirtuProfStore()?.setAvailability({
          dockVisible: this.showVirtuProfDock,
          assistantAvailable: this.virtuProfAvailable,
        });
      },
    },
    virtuProfAvailable() {
      useOptionalVirtuProfStore()?.setAvailability({
        dockVisible: this.showVirtuProfDock,
        assistantAvailable: this.virtuProfAvailable,
      });
    },
    mainView() {
      this.emitVirtuProfContext();
      this.emitToolGuide();
      this.emitViewGuide();
    },
    currentView() {
      this.emitVirtuProfContext();
      this.emitViewGuide();
    },
    mode() {
      this.emitVirtuProfContext();
      this.emitViewGuide();
    },
    toolsView() {
      this.emitVirtuProfContext();
      this.emitToolGuide();
    },
    selectedPool() {
      // GitHub #68: the next pool's statistics report their own basis.
      this.poolStatsBasis = 'leitner';
      this.emitVirtuProfContext();
      this.emitViewGuide();
    },
    selectedCourse() {
      this.emitVirtuProfContext();
      this.emitViewGuide();
    },
    selectedStudent() {
      this.emitVirtuProfContext();
    },
    toolsTabs() {
      this.ensureActiveToolVisible();
    },
    // Switching to the student view while Manage or Statistics is open would keep rendering
    // a mode the student view does not offer.
    filteredModes(modes) {
      if (this.selectedPool && !modes.some((m) => m.id === this.mode)) {
        // Keep a learner in a learner mode (Arena gone with gamification off → Training); an
        // editor whose switch went off goes back to Manage.
        const fallback = modes.some((m) => m.id === 'train') ? 'train' : this.defaultPoolMode;
        this.setMode(fallback);
      }
    },
  },
  methods: {
    normalizeEnabledTools(enabledTools) {
      const source = Array.isArray(enabledTools) ? enabledTools : ALL_TOOL_IDS;
      return ALL_TOOL_IDS.filter((toolId) => source.includes(toolId));
    },
    async fetchEnabledTools() {
      try {
        const response = await axios.get(generateUrl('/apps/learning/api/settings/tools'));
        this.enabledTools = this.normalizeEnabledTools(response.data?.enabled_tools);
      } catch (err) {
        this.enabledTools = [...ALL_TOOL_IDS];
      }
      this.ensureActiveToolVisible();
    },
    ensureActiveToolVisible() {
      const visible = this.visibleToolsTabs;
      if (visible.length === 0) {
        this.toolsView = '';
        return;
      }
      if (!visible.find(t => t.id === this.toolsView)) {
        this.toolsView = visible[0].id;
      }
    },
    async fetchPersonalSettings() {
      try {
        const response = await axios.get(generateUrl('/apps/learning/api/settings/personal'));
        const lang = response.data?.content_language || '';
        this.contentLanguage = contentLanguageOrEmpty(lang);
        this.fsrsDetailedStats = (response.data?.fsrs_detailed_stats || 'no') === 'yes';
        this.virtuProfEnabled = (response.data?.virtuprof_enabled || 'yes') !== 'no';
        this.onboardingAcknowledged = response.data?.onboarding_acknowledged === 'yes';
        this.gamificationEnabled = response.data?.gamification_enabled !== false;
        this.virtuProfAvailable = response.data?.virtuprof_available !== false;
        this.onboardingEnabled = response.data?.onboarding_enabled !== false;
        // "Ruhige Darstellung": hydrate the a11y store on every page load. PersonalSettings.vue
        // does this too, but renders only on the settings route — without this line the avatars
        // animated again after each reload until Settings was opened.
        useOptionalA11yStore()?.loadFromServerPayload(response.data);
        // #66: "Automatisch abspielen" and "Töne" of the question player, from the same payload
        useOptionalQuestionMediaPrefsStore()?.loadFromServerPayload(response.data);
      } catch (err) {
        this.contentLanguage = '';
        this.fsrsDetailedStats = false;
        this.virtuProfEnabled = true;
        this.virtuProfAvailable = true;
        this.gamificationEnabled = true;
        // Codeberg #5: a failed load must SUPPRESS the onboarding, never force it. Showing it
        // again is the complaint; a server hiccup is no reason to inflict it on someone.
        this.onboardingAcknowledged = true;
      }
    },

    updateContentLanguage(lang) {
      this.contentLanguage = contentLanguageOrEmpty(lang);
    },
    updateVirtuProfEnabled(enabled) {
      this.virtuProfEnabled = enabled !== false;
    },
    updateFsrsDetailedStats(enabled) {
      this.fsrsDetailedStats = enabled === true;
    },
    handleVirtuProfAiChange(enabled) {
      this.virtuProfAiEnabled = enabled === true;
      if (!this.virtuProfAiEnabled && this.mainView === 'virtuprof-fullscreen') {
        this.closeVirtuProfFullscreen();
      }
    },
    handleVirtuProfEnabledChange(enabled) {
      this.virtuProfEnabled = enabled !== false;
      if (!this.virtuProfEnabled && this.mainView === 'virtuprof-fullscreen') {
        this.closeVirtuProfFullscreen();
      }
    },
    checkOnboarding() {
      // Codeberg #5: the server decides, localStorage is only the offline fallback. See
      // utils/onboardingGate.js — created() awaits fetchPersonalSettings() before this runs,
      // so the value is already in place and the wizard cannot flash up first.
      // GitHub #104: the admin can switch the introduction off for everyone.
      if (!this.onboardingEnabled) {
        return;
      }
      if (hasSeenOnboarding(this.onboardingAcknowledged, currentOnboardingUid())) {
        return;
      }
      this.showOnboarding = true;
    },
    onOnboardingDone(nextView = null) {
      this.showOnboarding = false;
      if (!this.onboardingReplay) {
        // The dock asked for the learning profile while the wizard was still open; without asking
        // again it offers to set up the one just saved, and that form would overwrite it.
        this.$refs?.virtuprof?.checkTelosOnboarding?.();
      }
      this.onboardingReplay = false;
      if (!nextView) {
        return;
      }
      if (nextView === this.mainView && nextView === 'pools') {
        // the list was loaded behind the wizard, before the chosen starter pool was imported
        this.$refs.poolList?.loadPools?.();
      } else {
        this.switchMainView(nextView);
      }
    },
    // GitHub #104: "Einführung erneut zeigen" in the personal settings. Opens the wizard again in
    // this browser only; finishing or skipping it acknowledges it on the server as before, and
    // nothing is reset there, so a closed tab does not bring it back on every device.
    // GitHub #104: the in-app admin page saved the switches; without this the page kept the
    // values it loaded with until a reload (dock still shown, replay button refused).
    applyAdminSwitches({ virtuProfAvailable, onboardingEnabled } = {}) {
      this.virtuProfAvailable = virtuProfAvailable !== false;
      this.onboardingEnabled = onboardingEnabled !== false;
      if (!this.showVirtuProfDock && this.mainView === 'virtuprof-fullscreen') {
        this.closeVirtuProfFullscreen();
      }
    },
    restartOnboarding() {
      if (!this.onboardingEnabled) {
        return;
      }
      this.showInstructorOnboarding = false;
      this.onboardingReplay = true;
      this.showOnboarding = true;
    },
    checkInstructorOnboarding() {
      // Codeberg #5: this used to fire alongside checkOnboarding() off the same storage key, so
      // an instructor got the wizard and then the slide tour on top of it. See
      // utils/onboardingGate.js — one intro, one decision.
      if (!this.onboardingEnabled) {
        this.showInstructorOnboarding = false;
        return;
      }
      this.showInstructorOnboarding = shouldShowInstructorIntro({
        role: this.userRole,
        acknowledged: this.onboardingAcknowledged,
        wizardShowing: this.showOnboarding,
        uid: currentOnboardingUid(),
      });
    },
    async onInstructorOnboardingDone() {
      this.showInstructorOnboarding = false;
      this.onboardingAcknowledged = true;
      try {
        await axios.post(generateUrl('/apps/learning/api/settings/personal/onboarding'));
      } catch (e) {
        // The local fallback below still records it for this browser.
      }
      try {
        window.localStorage.setItem(onboardingSeenKey(currentOnboardingUid()), 'yes');
      } catch (e) {
        // Ignore
      }
    },
    emitVirtuProf(triggerId, context = {}) {
      if (!this.appInitialized || this.userRole !== 'student') {
        return;
      }
      useOptionalVirtuProfStore()?.trigger(triggerId, context);
    },
    emitVirtuProfContext(context = null) {
      if (!this.appInitialized || this.userRole !== 'student') {
        return;
      }
      useOptionalVirtuProfStore()?.updateContext(context || this.virtuprofContextPayload());
    },
    emitToolGuide() {
      if (!this.appInitialized || this.userRole !== 'student' || this.mainView !== 'werkzeuge') {
        return;
      }
      const payload = this.toolGuidePayload(this.toolsView);
      if (payload) {
        useOptionalVirtuProfStore()?.guide(payload);
      }
    },
    currentViewKey() {
      if (this.mainView === 'virtuprof-fullscreen') {
        return null;
      }
      if (this.mainView === 'dashboard') {
        return 'view:dashboard';
      }
      if (this.mainView === 'settings') {
        return 'view:settings';
      }
      // Fresh-eyes C3 (#36): without its own key the Skill-Map emitted no guide, and VirtuProf kept
      // the previous one ("Dashboard — Your daily learning overview ...").
      if (this.mainView === 'skillmap') {
        return 'view:skillmap';
      }
      if (this.mainView === 'courses') {
        if (this.selectedCourse) {
          // Map CourseDetail tabs to view keys
          const tabMap = {
            'training': 'view:course-training',
            'leitner': 'view:course-leitner',
            'exam': 'view:course-exam',
            'my-progress': 'view:course-my-progress',
            'summary': 'view:course-summary',
            'leaderboard': 'view:course-leaderboard',
            'league': 'view:course-league',
            'arena': 'view:course-arena',
            'abenteuer': 'view:course-abenteuer',
            'pools': 'view:course-pools',
            'members': 'view:course-members',
            'progress': 'view:course-progress',
            'class-profile': 'view:course-class-profile',
            'heatmap': 'view:course-heatmap',
            'weak-questions': 'view:course-weak-questions',
            'announcements': 'view:course-announcements',
            'requests': 'view:course-requests',
            'mode-config': 'view:course-mode-config',
            // C5 persona sweep: learners get the tab's learner guide, not the instructor's
            // "Upload reference materials for students"; a co-instructor keeps the latter
            // A notice has one document area: its own guide, not the course's "Learning materials"
            'materials': isNoticeCourse(this.selectedCourse)
              ? (this.selectedCourse?.is_instructor === true && !this.studentViewOverride ? 'view:notice-manage' : 'view:notice-learner')
              : this.selectedCourse?.is_instructor === true && !this.studentViewOverride
                ? 'view:course-materials'
                : 'view:course-materials-learner',
            'curriculum': 'view:course-curriculum',
            'feed': 'view:course-feed',
            'buddies': 'view:course-buddies',
            'schwarm': 'view:course-schwarm',
            'knowledge': 'view:course-knowledge',
          };
          return tabMap[this.courseTab] || 'view:course-detail';
        }
        return 'view:courses';
      }
      if (this.mainView === 'pools') {
        if (this.currentView === 'abenteuer') {
          return 'view:abenteuer';
        }
        if (this.currentView === 'questions' && this.selectedPool) {
          if (this.mode === 'leitner') {
            return 'view:leitner';
          }
          if (this.mode === 'exam') {
            return 'view:exam';
          }
          if (this.mode === 'manage') {
            return 'view:pool-manage';
          }
          return 'view:training';
        }
        return 'view:pools';
      }
      return null;
    },
    emitViewGuide() {
      if (!this.appInitialized || this.userRole !== 'student') {
        return;
      }
      const viewKey = this.currentViewKey();
      if (!viewKey) {
        return;
      }
      const payload = this.viewGuidePayload(viewKey);
      if (payload) {
        useOptionalVirtuProfStore()?.guide(payload);
      }
    },
    viewGuidePayload(viewKey) {
      const guides = {
        'view:dashboard': {
          title: t('learning', 'Dashboard'),
          text: t('learning', 'Deine tägliche Lernübersicht: fällige Karten, Daily Challenge, Streak und Schnellzugriffe. Starte deine Lernsession von hier.'),
          shortText: t('learning', 'Tagesübersicht mit fälligen Karten, Challenge und Streak.'),
        },
        'view:courses': {
          title: t('learning', 'Kurse'),
          text: t('learning', 'Hier siehst du alle deine Kurse. Wähle einen Kurs, um die Lernmodi zu öffnen. Kurse können Training, Leitner, Prüfung und Arena enthalten.'),
          shortText: t('learning', 'Wähle einen Kurs, um deine Lernmodi zu öffnen.'),
        },
        'view:course-detail': {
          title: t('learning', 'Kursdetail'),
          text: t('learning', 'In diesem Kurs kannst du Training, Leitner, Richtig/Falsch oder Prüfungsmodus starten. Wähle den Modus, der zu deinem aktuellen Lernziel passt.'),
          shortText: t('learning', 'Starte Training, Leitner, Prüfung oder Arena in diesem Kurs.'),
        },
        // Student course tabs
        'view:course-training': {
          title: t('learning', 'Training'),
          text: t('learning', 'Training ist der Modus mit direktem Feedback für schnelles Üben. Wähle einen Pool, beantworte Fragen und sieh sofort, ob du richtig lagst.'),
          shortText: t('learning', 'Schnelles Üben mit sofortigem Feedback.'),
        },
        'view:course-leitner': {
          title: t('learning', 'Leitner-System'),
          text: t('learning', 'Das Leitner-System zeigt dir fällige Karten basierend auf deinem Fortschritt. Je öfter du eine Karte richtig beantwortest, desto seltener erscheint sie — bis sie gemeistert ist.'),
          shortText: t('learning', 'Beantworte fällige Karten. Richtige rücken vor, falsche gehen zurück.'),
        },
        'view:course-exam': {
          title: t('learning', 'Prüfung'),
          text: t('learning', 'Prüfungsmodus: keine Hinweise, ein Zeitlimit und dein Ergebnis erst am Ende. Vergibt der Kurs ein Zertifikat, siehst du vor dem Start, ob die Prüfung dafür zählt. Ein Probedurchlauf zählt nie.'),
          shortText: t('learning', 'Prüfungsmodus ohne Hinweise — Ergebnis erst nach allen Fragen.'),
        },
        'view:course-my-progress': {
          title: t('learning', 'Mein Fortschritt'),
          text: t('learning', 'Hier siehst du deinen persönlichen Lernfortschritt in diesem Kurs: gemeisterte Fragen, aktueller Streak, XP und Level. Verfolge, wie weit du gekommen bist.'),
          shortText: t('learning', 'Deine persönliche Statistik: gemeistert, Streak, XP.'),
        },
        'view:course-summary': {
          title: t('learning', 'Kursabschluss'),
          text: t('learning', 'Dein Kursabschluss fasst Meisterschaft, Sessions, Streaks, Badges und Problemstellen in einer Gesamtübersicht zusammen.'),
          shortText: t('learning', 'Kursübersicht mit Meisterschaft, Badges und Problemstellen.'),
        },
        'view:course-leaderboard': {
          title: t('learning', 'Rangliste'),
          text: t('learning', 'Die Rangliste ordnet alle Kursteilnehmer nach XP und gemeisterten Fragen. Sieh, wo du im Vergleich zu deinen Mitschülern stehst.'),
          shortText: t('learning', 'Kurs-Ranking nach XP und gemeisterten Fragen.'),
        },
        'view:course-league': {
          title: t('learning', 'Liga'),
          text: t('learning', 'Das Liga-System gruppiert Lernende in Stufen basierend auf wöchentlicher Aktivität. Bleib aktiv, um aufzusteigen — oder riskiere einen Abstieg.'),
          shortText: t('learning', 'Wöchentliche Wettbewerbsstufen basierend auf Aktivität.'),
        },
        'view:course-arena': {
          title: t('learning', 'Arena'),
          text: t('learning', 'Im Arena-Modus trittst du in Echtzeit-Quiz-Duellen an: Sprint (Schnellrunde) oder Elimination (letzter steht). Fordere deine Kurskameraden heraus!'),
          shortText: t('learning', 'Echtzeit-Quiz-Duelle: Sprint oder Elimination.'),
        },
        'view:course-abenteuer': {
          title: t('learning', 'Abenteuer'),
          text: t('learning', 'Der Abenteuermodus verpackt Lernen in eine Geschichte mit Verzweigungen. Löse Netzwerkprobleme, triff Entscheidungen und erreiche verschiedene Enden.'),
          shortText: t('learning', 'Story-basiertes Lernen mit verzweigten Pfaden.'),
        },
        // Instructor course tabs
        'view:course-pools': {
          title: t('learning', 'Kurs-Pools'),
          text: t('learning', 'Verwalte die Fragenpools dieses Kurses. Füge Pools hinzu oder entferne sie, lege sie als Pflicht oder optional für Studierende fest.'),
          shortText: t('learning', 'Pools für diesen Kurs verwalten.'),
        },
        'view:course-members': {
          title: t('learning', 'Mitglieder'),
          text: t('learning', 'Sieh und verwalte Kursmitglieder. Füge Studierende hinzu, weise Rollen zu oder entferne inaktive Mitglieder.'),
          shortText: t('learning', 'Kursmitglieder und Rollen verwalten.'),
        },
        'view:course-progress': {
          title: t('learning', 'Studierendenfortschritt'),
          text: t('learning', 'Übersicht aller Studierenden: gemeisterte Fragen, XP, letzte Aktivität. Erkenne, wer Hilfe braucht und wer voraus ist.'),
          shortText: t('learning', 'Fortschritt der Studierenden verfolgen und Risikolerner erkennen.'),
        },
        'view:course-class-profile': {
          title: t('learning', 'Klassen-Profil'),
          text: t('learning', 'Aggregiertes Klassenprofil aus dem Telos-Onboarding: Erfahrungslevel, Ziel-Zertifizierungen, Lernziele. Verstehe deine Klasse auf einen Blick.'),
          shortText: t('learning', 'Aggregierte Studierendenprofile und Lernziele.'),
        },
        'view:course-heatmap': {
          title: t('learning', 'Heatmap'),
          text: t('learning', 'Visuelle Heatmap, die zeigt welche Fragen leicht (grün) und welche schwer (rot) sind — klassenübergreifend. Erkenne Problemzonen schnell.'),
          shortText: t('learning', 'Schwierigkeits-Heatmap über alle Studierenden.'),
        },
        'view:course-weak-questions': {
          title: t('learning', 'Schwache Fragen'),
          text: t('learning', 'Fragen mit der höchsten Fehlerquote über alle Studierenden. Das sind die Themen, bei denen deine Klasse am meisten Probleme hat — fokussiere deinen Unterricht hier.'),
          shortText: t('learning', 'Fragen, die Studierende am häufigsten falsch beantworten.'),
        },
        'view:course-announcements': {
          title: t('learning', 'Ankündigungen'),
          text: t('learning', 'Veröffentliche Ankündigungen für alle Kursteilnehmer. Nutze sie für Prüfungserinnerungen, Terminänderungen oder Lerntipps.'),
          shortText: t('learning', 'Nachrichten für alle Studierenden veröffentlichen.'),
        },
        'view:course-requests': {
          // GitHub #40: the tab is named "Questions from learners"
          title: t('learning', 'Fragen von Lernenden'),
          text: t('learning', 'Studierenden-Anfragen und Fehlermeldungen. Prüfe gemeldete Fragen, beantworte Hilfeanfragen und verbessere deine Inhalte.'),
          shortText: t('learning', 'Studierenden-Anfragen und Fehlermeldungen prüfen.'),
        },
        'view:course-mode-config': {
          title: t('learning', 'Modus-Konfiguration'),
          text: t('learning', 'Aktiviere oder deaktiviere Lernmodi für diesen Kurs: Training, Leitner, Prüfung, Arena, Oldschool, Abenteuer. Steuere, worauf Studierende zugreifen können.'),
          shortText: t('learning', 'Lernmodi für Studierende aktivieren/deaktivieren.'),
        },
        'view:course-materials': {
          title: t('learning', 'Lernmaterial'),
          text: t('learning', 'Lade Lernmaterialien hoch und verwalte sie: PDFs, Links, Dokumente. Studierende sehen diese als Referenzmaterial neben ihren Fragen.'),
          shortText: t('learning', 'Referenzmaterialien für Studierende hochladen.'),
        },
        'view:course-materials-learner': {
          title: t('learning', 'Lernmaterial'),
          text: t('learning', 'Hier findest du die Unterlagen dieses Kurses. Gibt der Kurs Pflichtdokumente vor, öffnest du sie und bestätigst sie als gelesen. Alle anderen Dateien sind freiwillig.'),
          shortText: t('learning', 'Die Unterlagen dieses Kurses lesen.'),
        },
        'view:notice-learner': {
          title: t('learning', 'Aushang'),
          text: t('learning', 'Öffne das Dokument, lies es und bestätige, dass du es gelesen hast. Bestätigen kannst du erst nach dem Öffnen. Kommt eine neue Version, bestätigst du sie erneut.'),
          shortText: t('learning', 'Dokument öffnen, lesen und bestätigen.'),
        },
        'view:notice-manage': {
          title: t('learning', 'Aushang'),
          text: t('learning', 'Hier liegt das Dokument, das alle Zugewiesenen lesen und bestätigen. Mit einer neuen Version bestätigen alle erneut. Wer bestätigt hat, steht unter Zuweisung & Bericht.'),
          shortText: t('learning', 'Dokument und neue Versionen verwalten.'),
        },
        'view:course-curriculum': {
          title: t('learning', 'Lehrplan'),
          text: t('learning', 'Strukturiere deine Kursinhalte in Kapitel und Themen. Ordne Fragen Lehrplanzielen zu für gezieltes Lernen.'),
          shortText: t('learning', 'Inhalte in Kapitel und Themen organisieren.'),
        },
        // Pool-level views (outside courses)
        'view:training': {
          title: t('learning', 'Training'),
          text: t('learning', 'Hier übst du Fragen im Karteikarten-Stil. Nach jeder Antwort siehst du sofort, ob sie richtig war. Richtige Antworten wandern in höhere Leitner-Boxen.'),
          shortText: t('learning', 'Beantworte Fragen und lerne aus sofortigem Feedback.'),
        },
        'view:leitner': {
          title: t('learning', 'Leitner-System'),
          text: t('learning', 'Das Leitner-System zeigt dir fällige Karten basierend auf deinem Fortschritt. Je öfter du eine Karte richtig beantwortest, desto seltener erscheint sie — bis sie gemeistert ist.'),
          shortText: t('learning', 'Beantworte fällige Karten. Richtige rücken vor, falsche gehen zurück.'),
        },
        'view:exam': {
          title: t('learning', 'Prüfung'),
          text: t('learning', 'Prüfungsmodus: keine Hinweise, kein sofortiges Feedback, mit Zeitlimit. Dein Ergebnis siehst du erst am Ende.'),
          shortText: t('learning', 'Prüfungsmodus ohne Hinweise — Ergebnis erst nach allen Fragen.'),
        },
        'view:pool-manage': {
          title: t('learning', 'Pool-Verwaltung'),
          text: t('learning', 'Hier erstellst und verwaltest du Fragen in diesem Pool. Du kannst Fragen hinzufügen, bearbeiten, löschen und per CSV oder JSON importieren.'),
          shortText: t('learning', 'Fragen hinzufügen, bearbeiten, löschen und importieren.'),
        },
        'view:pools': {
          title: t('learning', 'Fragenpools'),
          text: t('learning', 'Hier siehst du alle deine Fragenpools. Wähle einen Pool, um mit dem Üben zu beginnen. Als Dozent kannst du auch Pools erstellen und verwalten.'),
          shortText: t('learning', 'Wähle einen Pool, um mit dem Üben zu beginnen.'),
        },
        'view:abenteuer': {
          title: t('learning', 'Abenteuermodus'),
          text: t('learning', 'Starte eine Kampagne und löse Netzwerkprobleme in einer Geschichte. Jede Entscheidung bringt dich weiter — Fehler kosten Lebenspunkte.'),
          shortText: t('learning', 'Löse Netzwerkprobleme in einer interaktiven Geschichte.'),
        },
        'view:skillmap': {
          title: t('learning', 'Skill-Map'),
          text: t('learning', 'Die Skill-Map zeigt jeden deiner Pools als Punkt. Die Farbe zeigt, wie oft du dort falsch antwortest: grün selten, orange teils, rot oft, grau noch keine Antworten. Klicke auf einen Punkt, um Details zu sehen und den Pool zu üben.'),
          shortText: t('learning', 'Deine Pools als Karte; die Farbe zeigt, wie oft du falsch antwortest.'),
        },
        'view:settings': {
          title: t('learning', 'Einstellungen'),
          text: t('learning', 'Persönliche Einstellungen: Lernsprache, Telos-Profil und VirtuProf-Optionen. Hier kannst du VirtuProf auch aktivieren oder deaktivieren.'),
          shortText: t('learning', 'Sprache, Telos-Profil und VirtuProf-Optionen einstellen.'),
        },
      };

      // GitHub #36: without gamification these views show no daily challenge, streak, XP,
      // level or badges; the guide must not promise them.
      if (!this.gamificationEnabled) {
        Object.assign(guides['view:dashboard'], {
          text: t('learning', 'Deine tägliche Lernübersicht: fällige Karten, Tagesfortschritt, Zeitplan und Schnellzugriffe. Starte deine Lernsession von hier.'),
          shortText: t('learning', 'Tagesübersicht mit fälligen Karten, Tagesfortschritt und Zeitplan.'),
        });
        Object.assign(guides['view:course-my-progress'], {
          text: t('learning', 'Hier siehst du deinen persönlichen Lernfortschritt in diesem Kurs: Sessions, deinen Stand pro Pool und deine letzten Sessions. Verfolge, wie weit du gekommen bist.'),
          shortText: t('learning', 'Deine persönliche Statistik: Sessions und Stand pro Pool.'),
        });
        Object.assign(guides['view:course-summary'], {
          text: t('learning', 'Dein Kursabschluss fasst Sessions, Genauigkeit und Problemstellen in einer Gesamtübersicht zusammen.'),
          shortText: t('learning', 'Kursübersicht mit Sessions, Genauigkeit und Problemstellen.'),
        });
      }

      const guide = guides[viewKey];
      if (!guide) {
        return null;
      }

      return {
        key: viewKey,
        title: guide.title,
        text: guide.text,
        shortText: guide.shortText,
      };
    },
    toolGuidePayload(toolId) {
      const guides = {
        subnet: {
          title: t('learning', 'Subnetzrechner'),
          text: t('learning', 'Dieses Tool zerlegt CIDR-Netzwerke in Netzadresse, Broadcast, Hostbereich und Binärform. Nutze es, wenn Subnetzmasken noch abstrakt wirken.'),
          shortText: t('learning', 'Der Subnetzrechner zeigt Netzwerk, Broadcast und Hostbereich für einen CIDR-Block.'),
        },
        dns: {
          title: t('learning', 'DNS-Resolver'),
          text: t('learning', 'Dieser Simulator durchläuft rekursive DNS-Lookups Schritt für Schritt. Er hilft dir zu sehen, welcher Server was antwortet und wo typische DNS-Fehler auftreten.'),
          shortText: t('learning', 'Der DNS-Resolver zeigt die Lookup-Kette vom Resolver bis zur autoritativen Antwort.'),
        },
        firewall: {
          title: t('learning', 'Firewall / ACL Builder'),
          text: t('learning', 'Hier baust du geordnete Firewall-Regeln und testest Pakete dagegen. Nützlich zum Verständnis von First-Match-Logik, Allow/Deny-Entscheidungen und Implicit Deny.'),
          shortText: t('learning', 'Der Firewall-Builder lässt dich Paketflüsse gegen geordnete ACL-Regeln testen.'),
        },
        portscan: {
          title: t('learning', 'Port-Scanner'),
          text: t('learning', 'Dieses Tool simuliert typische Scan-Ergebnisse für verschiedene Host-Profile. Nutze es, um Service-Exposition zu lesen und verdächtige offene Ports schnell zu erkennen.'),
          shortText: t('learning', 'Der Port-Scanner zeigt, welche Dienste ein Host exponiert und was das bedeutet.'),
        },
        routing: {
          title: t('learning', 'Routing-Tabelle'),
          text: t('learning', 'Dieser Simulator vergleicht Routen nach Präfixlänge und Metrik. Er macht Longest-Prefix-Match und Default-Route-Verhalten sichtbar statt rein theoretisch.'),
          shortText: t('learning', 'Der Routing-Tabellen-Simulator erklärt Longest-Prefix-Match und Routenauswahl.'),
        },
        nat: {
          title: t('learning', 'NAT-Tabelle'),
          text: t('learning', 'Dieses Tool demonstriert statisches NAT, dynamisches NAT und PAT mit Live-Übersetzungen. Sieh, wie interne und externe Adressen in jedem Modus umgeschrieben werden.'),
          shortText: t('learning', 'Der NAT-Simulator zeigt, wie private und öffentliche Adressen übersetzt werden.'),
        },
        wireshark: {
          title: t('learning', 'Wireshark Lite'),
          text: t('learning', 'Dieser Paket-Viewer reduziert Captures auf die wesentlichen Layer und Anomalien. Gedacht zum Üben des Protokoll-Lesens, ohne sich in jedem Feld zu verlieren.'),
          shortText: t('learning', 'Wireshark Lite hebt die wichtigen Paket-Layer und Anomalien hervor.'),
        },
        authflow: {
          title: t('learning', '802.1X Auth Flow'),
          text: t('learning', 'Dieser Simulator vergleicht EAP-basierte Authentifizierungsabläufe Schritt für Schritt. Verstehe, wer mit wem während 802.1X kommuniziert und wo Credentials oder Zertifikate geprüft werden.'),
          shortText: t('learning', 'Der Auth-Flow-Simulator vergleicht die wichtigsten 802.1X-Handshakes.'),
        },
      };

      const guide = guides[toolId];
      if (!guide) {
        return null;
      }

      return {
        key: `tool:${toolId}`,
        title: guide.title,
        text: guide.text,
        shortText: guide.shortText,
      };
    },
    virtuprofContextPayload() {
      // GitHub #40: VirtuProf merges each context into the previous one, so a course left out
      // here was not cleared. A course question sent from the dashboard then still went to the
      // last course's instructor, and one sent from a course page never carried the course id
      // and fell back to the admin inbox. Every payload states its course, null outside one;
      // a pool opened from a course keeps that course.
      const mainView = this.mainView === 'virtuprof-fullscreen' ? this.previousMainView : this.mainView;
      const fromCourse = mainView === 'pools' && this.poolFromCourse ? this.poolFromCourseObj : null;
      return {
        courseId: fromCourse?.id ?? null,
        courseTitle: fromCourse?.title || '',
        ...this.virtuprofAreaPayload(),
      };
    },
    virtuprofAreaPayload() {
      const mainView = this.mainView === 'virtuprof-fullscreen' ? this.previousMainView : this.mainView;
      if (mainView === 'dashboard') {
        return { area: 'dashboard' };
      }
      if (mainView === 'settings') {
        return { area: 'settings' };
      }
      if (mainView === 'werkzeuge') {
        return {
          area: `tool-${this.toolsView || 'overview'}`,
        };
      }
      if (mainView === 'skillmap') {
        return { area: 'skillmap' };
      }
      if (mainView === 'pools') {
        if (this.currentView === 'questions') {
          if (this.mode === 'gameshow') {
            const area = this.arenaSubMode ? `arena-${this.arenaSubMode}` : 'arena';
            return {
              area,
              poolName: this.selectedPool?.name || '',
            };
          }
          return {
            area: `pool-${this.mode}`,
            poolName: this.selectedPool?.name || '',
          };
        }
        if (this.currentView === 'smartQueue') {
          return { area: 'smartqueue' };
        }
        return { area: 'pools' };
      }
      if (mainView === 'courses') {
        if (this.selectedStudent) {
          return {
            area: 'course-my-progress',
            courseId: this.selectedCourse?.id ?? null,
            courseTitle: this.selectedCourse?.title || '',
          };
        }
        if (this.selectedCourse) {
          return {
            area: 'course-detail',
            courseId: this.selectedCourse.id ?? null,
            courseTitle: this.selectedCourse.title || '',
          };
        }
        return { area: 'courses' };
      }
      return { area: 'courses' };
    },
    currentUserId() {
      if (typeof OC !== 'undefined' && typeof OC.getCurrentUser === 'function') {
        return OC.getCurrentUser()?.uid || 'user';
      }
      return 'user';
    },
    lastActiveStorageKey() {
      return `learning:virtuprof:last-active:${this.currentUserId()}`;
    },
    triggerInitialVirtuProfHints() {
      if (this.userRole !== 'student' || this.initialVirtuProfHintsTriggered) {
        return;
      }
      this.initialVirtuProfHintsTriggered = true;
      this.emitVirtuProf('app-first-visit');
      try {
        const lastActiveRaw = window.localStorage.getItem(this.lastActiveStorageKey());
        const lastActive = lastActiveRaw ? Number(lastActiveRaw) : 0;
        const absenceMs = 7 * 24 * 60 * 60 * 1000;
        if (lastActive > 0 && (Date.now() - lastActive) >= absenceMs) {
          this.emitVirtuProf('return-after-absence');
        }
        window.localStorage.setItem(this.lastActiveStorageKey(), String(Date.now()));
      } catch (e) {
        // Ignore local storage failures.
      }
    },
    clearVirtuProfDuel() {
      this.pendingVirtuProfDuel = {
        courseId: null,
        duelCode: '',
      };
    },
    async openVirtuProfDuel(payload) {
      const courseId = Number(payload?.courseId || 0);
      const duelCode = String(payload?.duelCode || '').trim();
      if (!courseId || !duelCode) {
        return;
      }

      this.selectedStudent = null;
      this.courseView = 'list';
      this.pendingVirtuProfDuel = {
        courseId,
        duelCode,
      };

      try {
        const response = await axios.get(generateUrl('/apps/learning/api/courses/' + courseId));
        this.selectedCourse = {
          id: courseId,
          title: response.data?.title || '',
        };
      } catch (e) {
        this.selectedCourse = {
          id: courseId,
          title: '',
        };
      }
      this.pushAppRoute(this.courseRouteLocation(courseId, 'wettbewerb'));
    },

    handleTablistKeydown(event) {
      moveTablistFocus(event);
    },

    async fetchRole() {
      try {
        const response = await axios.get(generateUrl('/apps/learning/api/role'));
        this.userRole = response.data.role || 'student';
        this.roleGroup = typeof response.data.group === 'string' ? response.data.group : '';
        this.roleLoadFailed = false;
      } catch (err) {
        // Still fall back to the student view (the server enforces roles anyway), but say so:
        // a silent fallback hid Manage and import without any explanation (GitHub #34).
        console.error('[learning] Could not load the user role', err);
        this.userRole = 'student';
        this.roleLoadFailed = true;
      }
    },

    // Issue #10: persist student-view override and re-route to a sensible page
    // if the user is currently on a route that no longer matches the new view.
    setStudentViewOverride(enabled) {
      const next = !!enabled;
      this.studentViewOverride = next;
      try {
        if (typeof window !== 'undefined' && window.localStorage) {
          if (next) {
            window.localStorage.setItem('learning:view-as-student', 'yes');
          } else {
            window.localStorage.removeItem('learning:view-as-student');
          }
        }
      } catch (_e) {
        // localStorage may be unavailable (private mode) — fail silently
      }
      const studentRoutes = ['dashboard', 'skillmap', 'virtuprof-fullscreen'];
      const instructorRoutes = ['courses', 'course-tab'];
      const currentName = this.$route?.name;
      if (next && currentName && instructorRoutes.includes(currentName)) {
        this.pushAppRoute({ name: 'dashboard' });
      } else if (!next && currentName && studentRoutes.includes(currentName)) {
        this.pushAppRoute({ name: 'courses' });
      }
    },

    applyInitialAdventureRoute() {
      if (typeof window === 'undefined') {
        return false;
      }

      const params = new URLSearchParams(window.location.search || '');
      const requestedView = params.get('learningView');
      const coopParam = params.get('learningCoop');
      const coopCode = String(params.get('learningCoopCode') || '').trim().toUpperCase();
      const wantsCoop = ['1', 'true', 'yes'].includes(String(coopParam || '').toLowerCase()) || coopCode.length > 0;

      if (requestedView !== 'abenteuer' && !wantsCoop) {
        return false;
      }

      // GitHub #82: with gamification off the adventure does not exist here; the link explains
      // that instead of opening it anyway.
      if (this.gamificationEnabled === false) {
        this._pendingPoolLinkState = 'adventure-off';
        this.pushAppRoute({ name: 'pools' }, true);
        return true;
      }

      this._pendingAdventureRoute = {
        coop: wantsCoop,
        code: coopCode,
      };
      this.pushAppRoute({ name: 'pools' }, true);
      return true;
    },
    // GitHub #82: remembered across the redirect to the role's start view (dashboard or courses)
    noteUnknownPath(route) {
      this._pendingUnknownLink = cameFromUnknownPath(route);
    },
    navigateToDefaultRoute(replace = false) {
      const target = this.effectiveUserRole === 'student' ? { name: 'dashboard' } : { name: 'courses' };
      this.pushAppRoute(target, replace);
    },
    courseRouteLocation(courseId, tab = 'lernraum') {
      return {
        name: 'course-tab',
        params: {
          id: String(courseId),
          tab,
        },
      };
    },
    routeLocationForView(view) {
      if (view === 'dashboard') {
        return { name: 'dashboard' };
      }
      if (view === 'courses') {
        return { name: 'courses' };
      }
      if (view === 'pools') {
        return { name: 'pools' };
      }
      if (view === 'werkzeuge') {
        return { name: 'tools', query: this.toolsView ? { tool: this.toolsView } : {} };
      }
      if (view === 'skillmap') {
        return { name: 'skill-map' };
      }
      if (view === 'settings') {
        return { name: 'settings' };
      }
      if (view === 'virtuprof-fullscreen') {
        return { name: 'virtuprof' };
      }
      return null;
    },
    // Persona sweep (#36): "Back to courses" only cleared selectedCourse, so the address bar kept
    // /courses/<id>/<tab>: a reload or a bookmark reopened the course that was just left. The
    // route is the one source; its watcher (applyRouteState) clears the course.
    backToCourseList() {
      this.pushAppRoute({ name: 'courses' });
    },
    pushAppRoute(location, replace = false) {
      if (!this.$router || !location) {
        return;
      }
      const navigation = replace ? this.$router.replace(location) : this.$router.push(location);
      if (navigation && typeof navigation.catch === 'function') {
        navigation.catch(() => {});
      }
    },
    applyRouteState(route) {
      if (!route) {
        return;
      }

      if (route.name === 'home') {
        if (this.appInitialized) {
          this.noteUnknownPath(route);
          this.navigateToDefaultRoute(true);
        }
        return;
      }

      // GitHub #82: the note about an unknown address belongs to the start view it led to and
      // goes with the next navigation.
      this.unknownLinkNotice = this._pendingUnknownLink === true;
      this._pendingUnknownLink = false;

      // Left by the browser's back button or the navigation: the queue is over. Kept, it would
      // show for a moment when a course opens a pool next (that navigation skips the reset).
      if (route.name !== 'pools' && this.currentView === 'smartQueue') {
        this.currentView = 'pools';
      }

      if (route.name === 'dashboard') {
        this.mainView = 'dashboard';
        this.selectedCourse = null;
        this.selectedStudent = null;
        this.courseView = 'list';
        useOptionalCourseStore()?.setCourse(null);
        return;
      }

      if (route.name === 'courses') {
        this.mainView = 'courses';
        this.selectedCourse = null;
        this.selectedStudent = null;
        this.courseView = 'list';
        useOptionalCourseStore()?.setCourse(null);
        this.backToPools();
        return;
      }

      if (route.name === 'course-tab') {
        const courseId = Number(route.params?.id || 0);
        const routeTab = String(route.params?.tab || '').trim();
        this.mainView = 'courses';
        this.selectedStudent = null;
        this.courseView = 'list';
        // GitHub #82: /courses/abc or /courses/0 is a link to a course that never existed; it
        // opens the course view, which says so, instead of the list or the course left last.
        if (!Number.isInteger(courseId) || courseId <= 0) {
          this.selectedCourse = { id: 0, title: '' };
          useOptionalCourseStore()?.setCourse(null);
          return;
        }
        if (courseId) {
          if (!this.selectedCourse || Number(this.selectedCourse.id) !== courseId) {
            this.selectedCourse = {
              id: courseId,
              title: this.selectedCourse?.title || '',
            };
          }
          useOptionalCourseStore()?.setCourse(courseId);
          if (routeTab) {
            useOptionalCourseStore()?.setTab(routeTab);
          }
        }
        return;
      }

      if (route.name === 'pools') {
        this.mainView = 'pools';
        // openPoolFromCourse() sets the flag for exactly this navigation. Consume it here: the
        // watcher runs several promise steps after router.push(), so clearing it in $nextTick
        // came too early and backToPools() wiped the course context.
        if (this._skipRouteReset) {
          this._skipRouteReset = false;
        } else {
          this.backToPools();
        }
        if (this._pendingPoolLinkState) {
          this.poolLinkState = this._pendingPoolLinkState;
          this._pendingPoolLinkState = null;
        }
        // GitHub #82: ?poolId=abc or ?poolId=0 names no pool at all; it says so like a pool that
        // is gone, without asking the server. No poolId is the plain pool list.
        if (route.query?.poolId !== undefined) {
          const routePoolId = Number(route.query.poolId);
          if (Number.isInteger(routePoolId) && routePoolId > 0) {
            this.openPoolFromRoute(routePoolId);
          } else {
            this.poolLinkId = 0;
            this.poolLinkState = 'unavailable';
          }
        }
        if (this._pendingAdventureRoute) {
          this.currentView = 'abenteuer';
          this.adventureRoute = { ...this._pendingAdventureRoute };
          this._pendingAdventureRoute = null;
        }
        return;
      }

      if (route.name === 'tools') {
        if (this.selectedCourse?.id) {
          this.pushAppRoute(this.courseRouteLocation(this.selectedCourse.id, 'tools'), true);
        } else {
          this.pushAppRoute({ name: 'courses' }, true);
        }
        return;
      }

      if (route.name === 'skill-map') {
        this.mainView = 'skillmap';
        return;
      }

      if (route.name === 'settings') {
        this.mainView = 'settings';
        // GitHub #40: "Lernprofil öffnen" names the learning profile; it is part of the personal
        // settings, which an instructor or admin reaches through "Meine Einstellungen".
        if (route.query?.section === LEARNING_PROFILE_SECTION) {
          this.settingsSubTab = 'personal';
        }
        return;
      }

      if (route.name === 'virtuprof') {
        // GitHub #104: with the assistant switched off (by the admin or by the user) a bookmark
        // to /virtuprof would open an empty page; go to the start page instead.
        // Only once the settings are in: before that showVirtuProfDock is false for everyone.
        if (this.appInitialized && !this.showVirtuProfDock) {
          this.navigateToDefaultRoute(true);
          return;
        }
        this.mainView = 'virtuprof-fullscreen';
      }
    },

    switchMainView(view) {
      if (view === 'virtuprof-fullscreen') {
        this.openVirtuProfFullscreen();
        return;
      }

      if (this.mainView === 'virtuprof-fullscreen' && view !== 'virtuprof-fullscreen') {
        this.previousMainView = view;
      } else if (view !== 'virtuprof-fullscreen') {
        this.previousMainView = view;
      }
      this.pushAppRoute(this.routeLocationForView(view));
    },
    openVirtuProfFullscreen() {
      if (!this.showVirtuProfDock) {
        return;
      }
      const virtuProf = this.$refs.virtuprof;
      if (virtuProf) {
        if (!virtuProf.currentBubbleStep && typeof virtuProf.openHelpHome === 'function') {
          virtuProf.openHelpHome();
        }
        virtuProf.visible = true;
        virtuProf.isMinimized = false;
      }
      if (this.mainView !== 'virtuprof-fullscreen') {
        this.previousMainView = this.mainView;
      }
      this.pushAppRoute({ name: 'virtuprof' });
    },
    closeVirtuProfFullscreen() {
      const fallbackView = this.previousMainView && this.previousMainView !== 'virtuprof-fullscreen'
        ? this.previousMainView
        : (this.userRole === 'student' ? 'dashboard' : 'courses');
      this.pushAppRoute(this.routeLocationForView(fallbackView), true);
    },

    // --- Pools methods ---
    async selectPool(pool, { focusQuestionId = null } = {}) {
      this.selectedPool = pool;
      this.currentView = 'questions';
      this.error = null;
      this.poolPermission = pool.is_shared ? (pool.permission || 'read') : 'owner';
      // GitHub #46 (and #34 for empty pools): whoever can edit the pool lands in Manage, the
      // others in Training. Set before the count request, so the first render is the right tab.
      this.setMode(this.defaultPoolMode);
      // GitHub #98: a question picked in the pool search opens in the question list: the editor
      // where the pool may be edited, "Fragen ansehen" for a read share. Only where that tab is
      // offered — a learner never gets it (it would show a read share's answer keys).
      this.poolFocusQuestionId = null;
      if (focusQuestionId && this.filteredModes.some((m) => m.id === 'manage')) {
        this.poolFocusQuestionId = focusQuestionId;
        if (this.mode !== 'manage') {
          this.setMode('manage');
        }
      }
      await this.refreshQuestionCount(pool, true);
    },
    // this.selectedPool is a reactive proxy, never === the raw object passed in; compare ids.
    isSelectedPool(pool) {
      return !!pool && !!this.selectedPool && this.selectedPool.id === pool.id;
    },
    async refreshQuestionCount(pool = this.selectedPool, reportErrors = false) {
      if (!pool) {
        return null;
      }
      try {
        const response = await axios.get(
          generateUrl('/apps/learning/api/pools/' + pool.id + '/questions')
        );
        if (this.isSelectedPool(pool)) {
          this.questionCount = response.data.length;
          this.pbqQuestionCount = response.data.filter((q) => q?.question_type === 'pbq').length;
        }
        return response.data.length;
      } catch (err) {
        if (reportErrors && this.isSelectedPool(pool)) {
          this.error = t('learning', 'Fragenanzahl konnte nicht geladen werden');
          this.questionCount = 0;
          this.pbqQuestionCount = 0;
        }
        return null;
      }
    },
    async openPoolFromRoute(poolId) {
      this.poolLinkId = poolId;
      this.poolLinkState = '';
      let pool;
      try {
        pool = (await axios.get(generateUrl('/apps/learning/api/pools/' + poolId))).data;
      } catch (err) {
        // GitHub #82: the server answers 404 for a pool that is gone, never existed or is not
        // shared with this person, and never says which; 403 is shown the same way.
        const status = err?.response?.status;
        if (status !== 404 && status !== 403) {
          console.error('[learning] Could not open the pool from the link', err);
        }
        this.poolLinkState = status === 404 || status === 403 ? 'unavailable' : 'failed';
        return;
      }
      await this.selectPool(pool);
    },
    // GitHub #82: "Back to the pools" from a dead pool link: the list, and an address without the
    // dead id, so a reload does not show the notice again.
    leavePoolLink() {
      this.poolLinkState = '';
      this.poolLinkId = 0;
      this.pushAppRoute({ name: 'pools' }, true);
    },
    backToPools() {
      this.poolLinkState = '';
      this.currentView = 'pools';
      this.selectedPool = null;
      this.mode = 'train';
      this.arenaSubMode = null;
      this.poolPermission = 'owner';
      this.error = null;
      this.poolFromCourse = false;
      this.poolFromCourseObj = null;
      this.adventureRoute = {
        coop: false,
        code: '',
      };
    },
    // GitHub #69: every "back" inside the pool window (header, Training's empty states, the
    // question list) returns where the pool was opened from. From a course, backToPools() landed
    // on the pool list, empty for a co-instructor whose course pools belong to a colleague.
    leavePool() {
      if (this.poolFromCourse) {
        this.backToCourse();
      } else {
        this.backToPools();
      }
    },
    backToCourse() {
      const course = this.poolFromCourseObj;
      this.currentView = 'pools';
      this.selectedPool = null;
      this.mode = 'train';
      this.arenaSubMode = null;
      this.poolPermission = 'owner';
      this.error = null;
      this.poolFromCourse = false;
      this.poolFromCourseObj = null;
      if (course) {
        this.selectedCourse = course;
        useOptionalCourseStore()?.setCourse(course.id || null);
        this.pushAppRoute(this.courseRouteLocation(course.id || this.courseId, 'lernraum'));
      } else {
        useOptionalCourseStore()?.setCourse(null);
        this.pushAppRoute({ name: 'courses' });
      }
    },
    openSmartQueue(payload) {
      // The dashboard's maintenance widget asks for the maintenance queue (audit #41).
      this.showSmartQueue(payload && payload.maintenance ? 'maintenance' : 'queue');
    },
    // The queue renders on the pools route only. Started on "Today", setting the view alone
    // changed nothing on the screen; the navigation must not reset the view it leads to.
    showSmartQueue(mode) {
      this.smartQueueMode = mode;
      this.currentView = 'smartQueue';
      const from = this.$route?.name;
      this.smartQueueFromDashboard = from === 'dashboard';
      if (from !== 'pools') {
        this._skipRouteReset = true; // consumed by applyRouteState('pools')
        this.pushAppRoute({ name: 'pools' });
      }
    },
    // One history entry back, not another push: the browser's back button then leaves "Today"
    // instead of returning to the queue's address.
    leaveSmartQueue() {
      if (this.smartQueueFromDashboard) {
        this.smartQueueFromDashboard = false;
        this.$router.back();
        return;
      }
      this.backToPools();
    },
    // "Today" → Tools with exactly one course that offers tools.
    openToolsOfCourse(courseId) {
      this.pushAppRoute(this.courseRouteLocation(courseId, 'tools'));
    },
    openCourseTool(_toolId) {
      if (this.selectedCourse?.id) {
        this.pushAppRoute(this.courseRouteLocation(this.selectedCourse.id, 'tools'));
        return;
      }
      this.pushAppRoute({ name: 'courses' });
    },
    openRemediation() {
      this.showSmartQueue('remediation');
    },
    setPoolPractise(enabled) {
      const next = !!enabled;
      this.poolPractise = next;
      try {
        if (typeof window !== 'undefined' && window.localStorage) {
          if (next) {
            window.localStorage.setItem(poolPractiseKey(), 'yes');
          } else {
            window.localStorage.removeItem(poolPractiseKey());
          }
        }
      } catch (_e) {
        // localStorage may be unavailable (private mode): the switch holds for this visit
      }
    },
    setMode(newMode) {
      if (newMode === 'swipe') {
        newMode = 'train';
      }
      // GitHub #46: any path into a learner mode (empty-state button, VirtuProf, a back link)
      // keeps working for an editor: it turns the practise switch on instead of opening a tab
      // the tab bar does not show.
      if (this.canManagePool && !this.poolPractise && LEARNER_POOL_MODES.includes(newMode)) {
        this.setPoolPractise(true);
      }
      // Questions added or deleted in Manage change the count the other modes start from;
      // without this, a pool filled in Manage still said "No questions" in Training.
      if (this.mode === 'manage' && newMode !== 'manage') {
        this.refreshQuestionCount();
      }
      this.mode = newMode;
      if (newMode !== 'gameshow') {
        this.arenaSubMode = null;
      } else {
        this.emitVirtuProf('arena-first-visit');
      }
      this.error = null;
    },
    onArenaSelectMode(mode) {
      this.arenaSubMode = mode;
      if (mode === 'sprint') {
        this.emitVirtuProf('gameshow-sprint-first-start');
      } else if (mode === 'elimination') {
        this.emitVirtuProf('gameshow-elimination-first-start');
      }
    },

    // --- Courses methods ---
    selectCourse(course) {
      this.selectedCourse = course;
      this.selectedStudent = null;
      useOptionalCourseStore()?.setCourse(course?.id || null);
      if (course?.id) {
        this.pushAppRoute(this.courseRouteLocation(course.id, 'lernraum'));
      }
    },
    selectStudent(studentInfo) {
      this.selectedStudent = studentInfo;
    },
    async openPoolFromCourse(poolId) {
      this.poolFromCourse = true;
      this.poolFromCourseObj = this.selectedCourse;
      this.selectedCourse = null;
      useOptionalCourseStore()?.setCourse(null);
      // Consumed by applyRouteState('pools'). Only set when the route really changes, otherwise
      // no watcher run would clear it and the next visit to the pool list would skip its reset.
      this._skipRouteReset = this.$route?.name !== 'pools';
      this.pushAppRoute({ name: 'pools' });
      try {
        const response = await axios.get(
          generateUrl('/apps/learning/api/pools/' + poolId)
        );
        const pool = response.data;
        this.selectPool({ id: pool.id, name: pool.name, is_shared: !!pool.is_shared, permission: pool.permission });
      } catch {
        this.selectPool({ id: poolId, name: '', is_shared: true, permission: 'read' });
      }
    },

    // --- Skill-Map methods ---
    async openPoolFromSkillMap(poolId) {
      this.pushAppRoute({ name: 'pools' });
      try {
        const response = await axios.get(
          generateUrl('/apps/learning/api/pools/' + poolId)
        );
        const pool = response.data;
        this.selectPool({ id: pool.id, name: pool.name, is_shared: !!pool.is_shared, permission: pool.permission });
      } catch {
        // Unknown permission: assume read. 'owner' offered Manage, which the server then refuses.
        this.selectPool({ id: poolId, name: '', is_shared: true, permission: 'read' });
      }
    },
  }
};
</script>

<style scoped>
.app-banner__body {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px 16px;
}
.student-view-banner,
.role-load-failed,
.unknown-link {
  margin-bottom: 12px;
}
#app-learning {
  padding: 24px 40px;
  max-width: 1720px;
  margin: 0 auto;
}

.app-shell {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 24px;
  align-items: start;
}

.app-main {
  min-width: 0;
}

.app-virtuprof-dock {
  min-width: 0;
}

.app-content-header {
  margin-bottom: 12px;
  padding-bottom: 12px;
  border-bottom: 1px solid var(--color-border);
}

.app-content-header h2 {
  font-size: 26px;
  font-weight: 700;
  letter-spacing: -0.3px;
  margin: 0;
  color: var(--color-main-text);
}

/* Top-level navigation */
.main-nav {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 24px;
  padding: 0 0 12px;
  border-bottom: 1px solid var(--color-border);
  width: 100%;
  max-width: 100%;
  overflow: visible;
}

.main-nav-btn {
  flex: 0 1 auto;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  max-width: 100%;
  padding: 10px 16px;
  border: 1px solid transparent;
  border-radius: 999px;
  background: transparent;
  cursor: pointer;
  font-weight: 600;
  font-size: 15px;
  color: var(--color-text-maxcontrast);
  margin-bottom: 0;
  line-height: 1.2;
  transition: color 0.2s, border-color 0.2s, background-color 0.2s;
  white-space: normal;
  word-break: normal;
  overflow-wrap: anywhere;
  text-align: center;
}

.main-nav-btn:hover {
  color: var(--color-main-text);
  background: var(--color-background-hover);
}

.main-nav-btn.active {
  color: var(--color-primary-element);
  border-color: color-mix(in srgb, var(--color-primary-element) 45%, var(--color-border));
  background: color-mix(in srgb, var(--color-primary-element) 10%, transparent);
}

/* Course sub-navigation — look and width: .lnc-tablist in styles/tabs.css (#46) */
.course-sub-nav {
  margin-bottom: 20px;
}

/* Pool view styles */
.pool-view-header {
  display: flex;
  align-items: center;
  gap: 16px;
  margin-bottom: 20px;
}

.pool-title {
  font-size: 22px;
  font-weight: 600;
  margin: 0;
  color: var(--color-main-text);
}

/* Pool window tabs — look and width: .lnc-tablist / .lnc-tab in styles/tabs.css (#46) */
.mode-selector {
  margin-bottom: 28px;
}

.pool-practise-switch {
  display: flex;
  justify-content: flex-end;
  margin-bottom: 8px;
}

.mode-description {
  font-size: 13px;
  color: var(--color-text-maxcontrast);
  margin: -16px 0 20px 0;
  padding: 0 8px;
  max-width: 900px;
}

@media (min-width: 1180px) {
  .app-shell--with-virtuprof {
    grid-template-columns: minmax(0, 1fr) minmax(320px, 372px);
  }

  .app-virtuprof-dock {
    position: sticky;
    top: 0;
  }
}

@media (max-width: 768px) {
  #app-learning { padding: 16px; }
  .app-shell { gap: 16px; }
  .pool-view-header { flex-direction: column; align-items: flex-start; }
  .main-nav-btn { padding: 9px 14px; font-size: 14px; }
}
</style>
