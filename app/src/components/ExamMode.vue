<template>
  <div class="exam-mode">
    <NcLoadingIcon v-if="isLoading" class="loading-overlay" />

    <!-- Setup Screen -->
    <div v-if="screen === 'setup'" class="setup-screen">
      <h3 class="exam-title" tabindex="-1">{{ examTitle }}</h3>
      <p v-if="practice && practiceConfig?.requiredOnly" class="exam-description">{{ t('learning', 'Questions are drawn at random from the required pools of this course, a new selection on every attempt. No feedback until the end, then a review with explanations. Practice exams do not count towards a certificate.') }}</p>
      <p v-else-if="practice" class="exam-description">{{ t('learning', 'Questions are drawn at random from all pools of this course, a new selection on every attempt. No feedback until the end, then a review with explanations. Practice exams do not count towards a certificate.') }}</p>
      <p v-else class="exam-description">{{ setupDescription }}</p>

      <div class="preset-grid">
        <div
          v-for="preset in visiblePresets"
          :key="preset.id"
          class="preset-card"
        >
          <div class="preset-icon">{{ preset.icon }}</div>
          <div class="preset-content">
            <h4 class="preset-title">{{ preset.title }}</h4>
            <p class="preset-meta">{{ preset.meta }}</p>
            <p v-if="preset.note" class="preset-note">{{ preset.note }}</p>
            <p v-if="preset.kind === 'exam' && setupWaitSeconds > 0" class="preset-note setup-wait" data-test="setup-wait">
              <span aria-hidden="true">{{ setupWaitText }}</span>
              <span class="hidden-visually">{{ setupNextStartText }}</span>
            </p>
            <NcButton
              variant="primary"
              wide
              :disabled="isLoading || preset.disabled === true"
              @click="startExam(preset)"
            >
              {{ preset.buttonLabel }}
            </NcButton>
          </div>
        </div>
      </div>

      <div class="start-actions">
        <NcButton variant="tertiary" @click="$emit('back')">{{ t('learning', 'Back') }}</NcButton>
      </div>
    </div>

    <!-- Exam Active Screen -->
    <div v-else-if="screen === 'exam'" ref="examScreen" class="exam-screen">
      <!-- one line: stacked, these pushed the running exam's first question below the screen -->
      <div class="exam-status">
        <div v-if="isTimed" :class="['timer-display', timerColorClass]">
          {{ formattedTimeLeft }}
        </div>
        <div v-else class="timer-display timer-untimed">{{ t('learning', 'No time limit') }}</div>
        <span v-if="attemptNo" class="exam-status__item">{{ t('learning', 'Attempt #{n}', { n: attemptNo }) }}</span>
        <span class="exam-status__item" data-test="exam-answered">{{ answeredCount }} / {{ questions.length }} {{ t('learning', 'answered') }}</span>
      </div>
      <NcProgressBar :value="progressPercentage" class="exam-progress" />
      <p v-if="resumedFromServer" class="resume-note">{{ t('learning', 'Active exam resumed from server state.') }}</p>
      <p v-if="lockDenied" class="lock-note">{{ t('learning', 'This exam is active in another tab. This tab is read-only.') }}</p>
      <NcNoteCard type="info" class="exam-mode-banner">
        {{ t('learning', 'Exam mode active — no feedback until the end') }}
      </NcNoteCard>

      <div v-if="currentQuestion" ref="questionCard" class="question-card">
        <QuestionLanguageSwitcher v-model="questionLanguage" :question="currentQuestion" />
        <!-- Snake timer border -->
        <svg v-if="snakeReady && isTimed"
             :class="['snake-svg', snakeColorClass]"
             :width="snakeWidth" :height="snakeHeight">
          <rect
            class="snake-line"
            x="1.5" y="1.5"
            :width="snakeWidth - 3" :height="snakeHeight - 3"
            rx="15" ry="15"
            fill="none"
            stroke-width="3"
            stroke-linecap="round"
            pathLength="1000"
            stroke-dasharray="1000"
            :stroke-dashoffset="snakeDashoffset"
          />
        </svg>
        <div class="question-number">{{ t('learning', 'Question {n} of {total}', { n: currentQuestionIndex + 1, total: questions.length }) }}</div>
        <QuestionScenario :question="currentQuestion" />
        <img v-if="currentQuestion.image_path" :src="questionImageUrl(currentQuestion.id)" alt="" class="question-image" />
        <QuestionText tag="div" class="question-text" :text="currentQuestion.text" />

        <div v-if="isCurrentMulti && currentQuestion.question_type !== 'pbq'" class="multi-hint">{{ t('learning', 'Select all correct answers') }}</div>

        <PbqRenderer
          v-if="currentQuestion && currentQuestion.question_type === 'pbq'"
          :question="currentQuestion"
          :initial-value="pbqAnswers[currentQuestion.id] || null"
          :disabled="screen !== 'exam' || lockDenied"
          @change="(ans) => { pbqAnswers[currentQuestion.id] = ans }"
          @submit="(ans) => { pbqAnswers[currentQuestion.id] = ans; userAnswers[currentQuestion.id] = 'pbq_submitted'; advanceToNext() }"
          @skip="skipQuestion"
        />
        <div v-else-if="isCurrentOpen" class="open-answer-area">
          <textarea
            :value="openAnswerTexts[currentQuestion.id] || ''"
            @input="openAnswerTexts[currentQuestion.id] = $event.target.value"
            :placeholder="t('learning', 'Type your answer...')"
            rows="3"
            class="nc-input open-textarea"
            dir="auto"
          ></textarea>
          <NcButton variant="primary" @click="submitOpenExamAnswer" :disabled="lockDenied || !openAnswerTexts[currentQuestion.id] || !openAnswerTexts[currentQuestion.id].trim()">
            {{ t('learning', 'Submit Answer') }}
          </NcButton>
        </div>
        <div v-else class="answer-options">
          <button
            v-for="answer in currentQuestion.answers"
            :key="answer.id"
            class="answer-btn"
            dir="auto"
            :class="{ 'answer-selected': isAnswerSelected(answer.id) }"
            :disabled="lockDenied"
            @click="answerQuestion(answer.id)"
          >
            {{ answer.text }}
          </button>
        </div>

        <NcButton v-if="isCurrentMulti && multiSelections[currentQuestion.id] && multiSelections[currentQuestion.id].length > 0"
          variant="primary" wide @click="confirmMultiAnswer" class="confirm-btn" :disabled="lockDenied">
          {{ t('learning', 'Confirm Selection') }}
        </NcButton>
        <NcButton v-if="currentQuestion && currentQuestion.question_type !== 'pbq'" variant="secondary" wide @click="skipQuestion" class="skip-btn" :disabled="lockDenied">{{ t('learning', 'Skip') }}</NcButton>
      </div>
      <p class="hotkey-note">{{ t('learning', 'Hotkeys: 1-8 select answer, Enter confirms/next') }}</p>

      <!-- Question navigation bar -->
      <div class="nav-bar">
        <div ref="questionDots" class="nav-bar-inner">
          <div
            v-for="(q, index) in questions"
            :key="q.id"
            :class="['nav-dot', {
              'nav-dot-current': index === currentQuestionIndex,
              'nav-dot-answered': userAnswers[q.id] !== undefined && userAnswers[q.id] !== null
            }]"
            tabindex="0"
            role="button"
            :aria-label="t('learning', 'Question {n}', { n: index + 1 })"
            @click="jumpToQuestion(index)"
            @keydown.enter="jumpToQuestion(index)"
            @keydown.space.prevent="jumpToQuestion(index)"
          >
            {{ index + 1 }}
          </div>
        </div>
        <NcButton variant="error" class="end-exam-btn" :disabled="lockDenied" @click="confirmEndExam">
          {{ t('learning', 'End Exam') }}
        </NcButton>
        <NcButton variant="tertiary" class="abort-exam-btn" :disabled="lockDenied" @click="confirmAbortExam">
          {{ t('learning', 'Abort') }}
        </NcButton>
      </div>

      <!-- Not window.confirm(): that stops the countdown, and an exam left there past its deadline
           would be closed without the answers. -->
      <NcModal v-if="endConfirmOpen" size="small" :name="t('learning', 'End Exam')" @close="endConfirmOpen = false" @closing="endConfirmOpen = false">
        <div class="end-exam-confirm">
          <p>{{ t('learning', '{answered} of {total} questions answered. End the exam now?', { answered: answeredCount, total: questions.length }) }}</p>
          <div class="end-exam-confirm__actions">
            <NcButton variant="tertiary" data-test="exam-end-cancel" @click="endConfirmOpen = false">{{ t('learning', 'Cancel') }}</NcButton>
            <NcButton variant="error" data-test="exam-end-confirm" :disabled="lockDenied" @click="finishExam()">{{ t('learning', 'End Exam') }}</NcButton>
          </div>
        </div>
      </NcModal>
    </div>

    <!-- Results Screen -->
    <div v-else-if="screen === 'results'" ref="resultsScreen" class="results-screen">
      <h3 class="exam-title">{{ t('learning', 'Exam Results') }}</h3>
      <p v-if="resultsData && resultsData.timed_out" class="timeout-note">
        {{ t('learning', 'Time limit reached. The exam was auto-submitted.') }}
      </p>

      <div v-if="resultsData" class="results-summary">
        <div class="result-banner" :class="resultBannerClass">
          <div v-if="poolName && !isPracticeResult" class="result-banner__pool" data-test="result-pool"><bdi>{{ poolName }}</bdi></div>
          <div v-if="scoreWithheld" class="result-banner__status" data-test="score-withheld">{{ t('learning', 'The result is not shown while an exam on these questions is running.') }}</div>
          <div v-else-if="scoreOnlyResult" class="result-banner__status">{{ t('learning', 'Prüfung beendet') }}</div>
          <div v-else class="result-banner__status">{{ passedExam ? t('learning', 'Passed') : t('learning', 'Not passed') }}</div>
          <template v-if="!scoreWithheld">
            <div v-if="usesPercentScore" class="result-banner__scaled-score">
              <span ref="examScoreNumber">{{ resultsData.score_percentage }}</span>%
            </div>
            <div v-else class="result-banner__scaled-score">
              <span ref="examScoreNumber">{{ scaledExamScore }}</span>/<span>{{ examMaxScore }}</span>
            </div>
            <div v-if="isPracticeResult" class="result-banner__threshold">
              {{ t('learning', 'Pass mark: {percent}%', { percent: resultsData.pass_percent }) }}
            </div>
            <div v-else-if="coursePassMarkApplies" class="result-banner__threshold">
              {{ t('learning', 'Pass mark: {percent}%', { percent: coursePassMark.threshold }) }}
            </div>
            <div v-else-if="!scoreOnlyResult" class="result-banner__threshold">
              {{ t('learning', 'Passing score: {score}/{max}', { score: examPassScore, max: examMaxScore }) }}
            </div>
          </template>
          <!-- "Passed 100%" alone read as the whole course being done -->
          <div v-if="requiredProgressText" class="result-banner__required" data-test="result-required">{{ requiredProgressText }}</div>
        </div>

        <!-- GitHub #35: what this attempt means for the course certificate -->
        <NcNoteCard v-if="certificationMessage" :type="certificationMessage.type" class="certification-result">
          <p v-if="certificationMessage.expiry" class="certification-result__text">{{ certificationMessage.expiry }}</p>
          <p class="certification-result__text">{{ certificationMessage.text }}</p>
          <p v-if="certificationMessage.retake" class="certification-result__retake">{{ certificationMessage.retake }}</p>
          <NcButton
            v-if="certificationMessage.verificationId"
            :variant="resultGuidance ? 'secondary' : 'primary'"
            class="certification-result__action"
            @click="certificateModalOpen = true"
          >
            {{ t('learning', 'Open certificate') }}
          </NcButton>
        </NcNoteCard>

        <div class="stats-grid">
          <div v-if="!scoreWithheld" class="stat-item">
            <div class="stat-value">{{ resultsData.correct_answers }} / {{ resultsData.total_questions }}</div>
            <div class="stat-label">{{ t('learning', 'Correct answers') }}</div>
          </div>
          <div v-if="!scoreWithheld" class="stat-item">
            <div class="stat-value">{{ resultsData.score_percentage }}%</div>
            <div class="stat-label">{{ t('learning', 'Score') }}</div>
          </div>
          <div class="stat-item">
            <div class="stat-value">{{ timeTaken }}</div>
            <div class="stat-label">{{ t('learning', 'Time') }}</div>
          </div>
          <div v-if="gamificationEnabled" class="stat-item">
            <div class="stat-value">{{ questionsPerMinute }}</div>
            <div class="stat-label">{{ t('learning', 'Q/min') }}</div>
          </div>
        </div>
      </div>

      <h4 v-if="reviewLevel !== 'score'" class="review-title">{{ t('learning', 'Detailed Review') }}</h4>
      <NcNoteCard v-if="reviewWithheld && reviewLevel === 'score'" type="info" data-test="review-score-only">
        {{ t('learning', 'This course shows only the score after an exam, no questions or answers.') }}
      </NcNoteCard>
      <NcNoteCard v-else-if="reviewWithheld" type="warning">
        {{ t('learning', 'The review is hidden while you have an exam running in this course, because it would show the answers. It is available again once that exam is finished.') }}
      </NcNoteCard>
      <NcNoteCard v-if="!reviewWithheld && reviewLevel === 'wrong'" type="info" data-test="review-wrong-only">
        {{ t('learning', 'This course shows which questions were wrong, but not the correct answers.') }}
      </NcNoteCard>
      <div class="review-list" v-if="!reviewWithheld && sortedDetailedResults.length > 0">
        <div
          v-for="(res, index) in sortedDetailedResults"
          :key="index"
          :class="['review-item', res.isCorrect ? 'review-correct' : 'review-wrong']"
        >
          <QuestionScenario :question="{ scenario: res.scenario }" compact />
          <div class="review-question" dir="auto">{{ index + 1 }}. <QuestionText :text="res.questionText" /></div>
          <!-- Correct answers withheld: right/wrong in words, not only by colour (no other cue is left). -->
          <div v-if="res.answersWithheld" :class="['review-verdict', res.isCorrect ? 'text-success' : 'text-error']" data-test="review-verdict">
            {{ res.isCorrect ? '\u2713 ' + t('learning', 'Correct') : '\u2717 ' + t('learning', 'Wrong') }}
          </div>
          <template v-if="res.isOpen">
            <div class="open-answer-review">
              <div class="open-review-row"><strong>{{ t('learning', 'Your answer') }}:</strong> <span dir="auto">{{ res.userAnswerText || t('learning', 'Skipped') }}</span></div>
              <div v-if="!res.answersWithheld && res.correctAnswerText" class="open-review-row"><strong>{{ t('learning', 'Model answer') }}:</strong> <span dir="auto">{{ res.correctAnswerText }}</span></div>
            </div>
          </template>
          <template v-else-if="res.isMulti && res.answerDetails && res.answersWithheld">
            <!-- Correct answers withheld by the course: only the learner's own selection. -->
            <div class="review-answers-detail">
              <div v-for="(ad, ai) in res.answerDetails" :key="ai"
                   dir="auto"
                   :class="['review-answer-item', ad.wasSelected ? 'ra-selected' : 'ra-neutral']">
                <span class="ra-icon">{{ ad.wasSelected ? '\u25CF' : '\u2014' }}</span>
                {{ ad.text }}
              </div>
            </div>
          </template>
          <template v-else-if="res.isMulti && res.answerDetails">
            <div class="review-answers-detail">
              <div v-for="(ad, ai) in res.answerDetails" :key="ai"
                   dir="auto"
                   :class="['review-answer-item', {
                     'ra-correct-selected': ad.isCorrect && ad.wasSelected,
                     'ra-wrong-selected': !ad.isCorrect && ad.wasSelected,
                     'ra-correct-missed': ad.isCorrect && !ad.wasSelected,
                     'ra-neutral': !ad.isCorrect && !ad.wasSelected
                   }]">
                <span class="ra-icon">{{ ad.isCorrect && ad.wasSelected ? '\u2713' : (!ad.isCorrect && ad.wasSelected ? '\u2717' : (ad.isCorrect && !ad.wasSelected ? '\u25CB' : '\u2014')) }}</span>
                {{ ad.text }}
              </div>
            </div>
          </template>
          <template v-else-if="res.isPbq && res.answersWithheld">
            <!-- The points are withheld with the answers; the verdict above says right or wrong. -->
          </template>
          <template v-else-if="res.isPbq">
            <!-- A PBQ has no answer rows: the server scored it in points (audit #37). -->
            <div class="review-answer">
              <span class="review-label">{{ t('learning', 'Your answer:') }}</span>
              <span :class="res.isCorrect ? 'text-success' : 'text-error'">
                <template v-if="res.pbqMaxPoints !== null">{{ res.pbqPoints }}/{{ res.pbqMaxPoints }} {{ t('learning', 'points') }}</template>
                <template v-else>{{ t('learning', 'Skipped') }}</template>
              </span>
            </div>
          </template>
          <template v-else>
            <div class="review-answer">
              <span class="review-label">{{ t('learning', 'Your answer:') }}</span>
              <span :class="res.isCorrect ? 'text-success' : 'text-error'" dir="auto">
                {{ res.userAnswerText || t('learning', 'Skipped') }}
              </span>
            </div>
            <div v-if="!res.isCorrect && res.correctAnswerText" class="review-answer">
              <span class="review-label">{{ t('learning', 'Correct:') }}</span>
              <span class="text-success" dir="auto">{{ res.correctAnswerText }}</span>
            </div>
          </template>
          <div v-if="res.explanation" class="review-explanation">
            <strong>{{ t('learning', 'Explanation:') }}</strong> <QuestionText :text="res.explanation" />
          </div>
          <!-- #66: only the practice review carries rich_feedback (server review policy) -->
          <RichFeedbackPanel :rich="res.richFeedback" :answers="res.reviewAnswers" :selected-ids="res.selectedIds" />
          <NcNoteCard v-if="shouldShowNote(res.noteVisible, res.instructorNote)" type="info">
            <strong>{{ t('learning', 'Note:') }}</strong> {{ res.instructorNote }}
          </NcNoteCard>
        </div>
      </div>

      <div v-if="resultsData && resultsData.xp_earned" class="xp-earned">+{{ resultsData.xp_earned }} XP</div>

      <!-- GitHub #92: in a certifying course every result ends with the one next step as the
        primary button; retaking is never the bright button after a pass. -->
      <div v-if="resultGuidance" class="result-guidance" data-test="result-guidance">
        <p v-if="resultGuidance.attemptsLine" class="result-guidance__attempts" data-test="result-attempts">
          {{ resultGuidance.attemptsLine }}
        </p>
        <template v-if="resultGuidance.kind === 'retry' && waitSeconds > 0">
          <p class="result-guidance__wait" data-test="result-wait">
            <span aria-hidden="true">{{ t('learning', 'Nächster Versuch möglich in {time}', { time: waitClock }) }}</span>
            <span class="hidden-visually" data-test="result-next-start">{{ nextStartText }}</span>
          </p>
        </template>
        <p class="hidden-visually" role="status">{{ retryReadyAnnouncement }}</p>
        <div class="start-actions">
          <NcButton
            v-if="resultGuidance.kind === 'certificate'"
            variant="primary"
            wide
            data-test="guide-certificate"
            @click="$emit('guide', 'summary')">
            {{ t('learning', 'Zu meinem Zertifikat') }}
          </NcButton>
          <NcButton
            v-else-if="resultGuidance.kind === 'next-pool' && resultGuidance.pool"
            variant="primary"
            wide
            class="next-exam-btn"
            data-test="guide-next-exam"
            @click="$emit('open-pool', resultGuidance.pool.id)">
            {{ resultGuidance.pool.label }}
          </NcButton>
          <NcButton
            v-else-if="resultGuidance.kind === 'next-pool'"
            variant="primary"
            wide
            data-test="guide-pools"
            @click="$emit('back')">
            {{ t('learning', 'Zur Prüfungsübersicht') }}
          </NcButton>
          <NcButton
            v-else-if="resultGuidance.kind === 'ask'"
            variant="primary"
            wide
            data-test="guide-ask"
            @click="$emit('guide', 'my-questions')">
            {{ t('learning', 'Frage an die Kursleitung') }}
          </NcButton>
          <NcButton
            v-else-if="resultGuidance.kind === 'retry' && guide && guide.materials"
            variant="primary"
            wide
            data-test="guide-materials"
            @click="$emit('guide', 'materials')">
            {{ t('learning', 'Zurück zum Lernmaterial') }}
          </NcButton>
          <NcButton
            v-if="resultGuidance.retake"
            :variant="resultGuidance.kind === 'retry' && !(guide && guide.materials) ? 'primary' : 'tertiary'"
            :disabled="resultGuidance.kind === 'retry' && waitSeconds > 0"
            data-test="guide-retake"
            @click="retakeExam">
            {{ t('learning', 'Prüfung wiederholen') }}
          </NcButton>
          <NcButton v-if="resultGuidance.pool" variant="tertiary" data-test="guide-pools" @click="$emit('back')">{{ t('learning', 'Zur Prüfungsübersicht') }}</NcButton>
          <NcButton v-else-if="resultGuidance.kind !== 'next-pool'" variant="tertiary" @click="$emit('back')">{{ t('learning', 'Back') }}</NcButton>
        </div>
      </div>
      <div v-else-if="!isLoading" class="start-actions">
        <NcButton variant="primary" wide @click="retakeExam">{{ t('learning', 'Retake Exam') }}</NcButton>
        <NcButton variant="tertiary" @click="$emit('back')">{{ t('learning', 'Back') }}</NcButton>
      </div>
      <BadgeUnlock :badges="newBadges" />
      <NcModal
        v-if="certificateModalOpen && certificationMessage && certificationMessage.verificationId"
        size="large"
        @close="certificateModalOpen = false"
      >
        <div class="certificate-modal-body">
          <Certificate :verification-id="certificationMessage.verificationId" />
        </div>
      </NcModal>
    </div>

    <!-- Submission failed or answers refused: the answers stay in this tab, nothing is scored yet -->
    <div v-else-if="screen === 'submit-error'" class="submit-error-screen" data-test="submit-error">
      <NcNoteCard type="error">
        <p v-if="resultFetchFailed">{{ t('learning', 'The exam is finished, but its result could not be loaded. Please try again.') }}</p>
        <p v-else-if="submitRejectedNumbers.length">
          {{ t('learning', 'The server did not accept the answers to these questions: {questions}. If you submit without them, they count as unanswered.', { questions: submitRejectedNumbers.join(', ') }) }}
        </p>
        <p v-else>{{ t('learning', 'Your answers could not be submitted. They are kept in this tab and the exam is not finished yet. Please try again.') }}</p>
      </NcNoteCard>
      <NcNoteCard v-if="pendingSaveFailed && !resultFetchFailed" type="warning">
        <p>{{ t('learning', 'Your unsent answers could not be kept in this browser. If you go back now, they are lost.') }}</p>
      </NcNoteCard>
      <div class="start-actions">
        <NcButton variant="primary" :disabled="isLoading" @click="retrySubmission">{{ t('learning', 'Try again') }}</NcButton>
        <NcButton v-if="submitRejectedNumbers.length && !resultFetchFailed" variant="secondary" :disabled="isLoading" @click="submitWithoutRejected">{{ t('learning', 'Submit without these answers') }}</NcButton>
        <NcButton variant="tertiary" :disabled="isLoading" @click="$emit('back')">{{ t('learning', 'Back') }}</NcButton>
      </div>
    </div>
  </div>
</template>

<script>
import { modeClosedMessage, requiredContentMessage } from '../utils/modeGate.js';
import NcButton from '@nextcloud/vue/components/NcButton';
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar';
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon';
import axios from '@nextcloud/axios';
import { getCurrentUser } from '@nextcloud/auth';
import { generateUrl } from '@nextcloud/router';
import { showError } from '@nextcloud/dialogs';
import { celebratePerfectSession } from '../confetti.js';
import { countUp } from '../countUp.js';
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard';
import BadgeUnlock from './BadgeUnlock.vue';
import QuestionText from './QuestionText.vue';
import QuestionScenario from './QuestionScenario.vue';
import RichFeedbackPanel from './RichFeedbackPanel.vue';
import PbqRenderer from './PbqRenderer.vue';
import QuestionLanguageSwitcher from './QuestionLanguageSwitcher.vue';
import { useOptionalVirtuProfStore } from '../stores/virtuProfStore.js';
import NcModal from '@nextcloud/vue/components/NcModal';
import Certificate from './Certificate.vue';
import { shouldShowNote } from '../utils/instructorNoteUtils.js';
import { attemptsLeft } from '../utils/certificationCycle.js';
import { nextStartText as formatNextStart, waitClock as formatWaitClock, waitCountdownText, waitSecondsUntil } from '../utils/examWait.js';

// Seconds before the deadline at which the countdown submits the exam. The server accepts the
// final batch for TrainingService::EXAM_SUBMIT_GRACE_SECONDS after the deadline.
const EXAM_AUTO_SUBMIT_LEAD_SECONDS = 5;
// Most answers the server accepts in one submitBatch request; longer exams are sent in parts.
const EXAM_BATCH_MAX_ANSWERS = 200;

// GitHub #35: the exam card is sized by the pool, not by a fixed CompTIA preset. At most 90
// questions, 1.5 minutes per question, capped at TrainingService's 7200-second maximum so the card
// never promises a time the server does not grant.
const EXAM_MAX_QUESTIONS = 90;
const EXAM_SECONDS_PER_QUESTION = 90;
const EXAM_MAX_SECONDS = 7200;
// GitHub #47: a course-configured count (up to 500) is sized by the same rule up to
// ExamScope::MAX_MINUTES; TrainingService grants that much when the course set the count.
const EXAM_SCOPE_MAX_SECONDS = 600 * 60;

// Placeholder values are shown as written: Vue escapes {{ }} and attributes itself; the default
// escaping of @nextcloud/l10n would show "Netzwerk &amp; Sicherheit" (GitHub #87 / #92 review).
const RAW = { escape: false, sanitize: false };

export default {
  name: 'ExamMode',
  components: { QuestionText, QuestionScenario, RichFeedbackPanel, NcButton, NcProgressBar, NcLoadingIcon, NcNoteCard, NcModal, BadgeUnlock, Certificate, PbqRenderer, QuestionLanguageSwitcher },
  props: {
    // Not needed for a course practice exam, which draws across all of the course's pools.
    poolId: { type: Number, default: null },
    courseId: { type: Number, default: null },
    // Codeberg #9: run the course's practice exam instead of the preset exams.
    practice: { type: Boolean, default: false },
    // { questions, minutes, passPercent } as configured by the instructor.
    practiceConfig: { type: Object, default: null },
    totalQuestions: { type: Number, required: true },
    contentLanguage: { type: String, default: '' },
    // GitHub #35: the course's certificate rule for this pool — { passPercent, countsForCertificate }
    // — or null when the course does not certify (or there is no course). A certifying course
    // judges every counting exam by its pass mark instead of the 720/900 scale.
    courseCertification: { type: Object, default: null },
    // GitHub #92: next possible start of a counting exam on this pool (server seconds, from the
    // pass status) and the server's clock minus the browser's; null/0 = no wait known.
    nextStartAt: { type: Number, default: null },
    serverClockOffset: { type: Number, default: 0 },
    // GitHub #35: the course's practice rules — { questions, minutes, passPercent } — when the course
    // offers practice exams; null hides the "Practice run" card. A practice run never counts.
    poolPractice: { type: Object, default: null },
    // GitHub #47: { questions, minutes } the course sets for this pool's exam (pool rule, else
    // course default), as the server computed and enforces it; null = the pool-sized card.
    examScope: { type: Object, default: null },
    // Fresh-eyes review (GitHub #36): the pool the exam is for, named in the heading. A course
    // with two required pools showed "Exam Mode" for both.
    poolName: { type: String, default: '' },
    // GitHub #36: the admin's global gamification switch. Off: no speed score (questions/minute).
    gamificationEnabled: { type: Boolean, default: true },
    // GitHub #92: where the result screen of a certifying course may lead —
    // { materials, certificate, askInstructor } (booleans: the course offers that tab to this
    // viewer). null = no guidance, the result screen stays as it was (pool window, tests).
    guide: { type: Object, default: null },
  },
  emits: ['back', 'guide', 'open-pool'],
  data() {
    return {
      // True after a pointer press, false again after Tab: a button clicked with the mouse keeps
      // focus, and Enter must then still mean "confirm / next", not a second click on it.
      focusFromPointer: false,
      screen: 'setup',
      isLoading: false,
      examPassScore: 720,
      examMaxScore: 900,

      session: null,
      questions: [],
      currentQuestionIndex: 0,
      userAnswers: {},
      timerInterval: null,
      timeLeftSeconds: null,
      examDurationSeconds: null,
      examStartTime: null,
      examEndTime: null,
      examDeadlineAt: null,
      // Server clock minus local clock, in seconds (audit #181): the countdown runs on the
      // server's time, so a wrong local clock cannot end the exam early or late.
      clockOffsetSeconds: 0,
      // GitHub #92: the clock of the countdown to the next possible start (server seconds)
      guideNowSeconds: 0,
      setupNowSeconds: 0,
      setupTimer: null,
      retakeNextStartAt: null,
      retakeClockOffset: 0,
      guideTimer: null,
      retryReadyAnnouncement: '',
      lastLockedStatusPollAt: 0,
      attemptNo: null,
      resumedFromServer: false,
      lockDenied: false,
      // Audit #36: this tab was read-only when the deadline came. It stays read-only until the
      // result is in, even if the answering tab frees the lock once its result is in.
      lockedAtDeadline: false,
      // The session is completed on the server, only fetching its result failed: the retry fetches it.
      resultFetchFailed: false,
      // The unsent answers could not be kept in localStorage: leaving the error screen loses them.
      pendingSaveFailed: false,
      tabLockId: null,
      lockHeartbeat: null,
      statusPollTimer: null,
      snakeWidth: 0,
      snakeHeight: 0,
      resizeObserver: null,

      resultsData: null,
      detailedResults: [],
      multiSelections: {},
      openAnswerTexts: {},
      pbqAnswers: {},
      // Submission state: questions whose answers the server stored (or already had), questions
      // the learner chose to submit without, refused questions, and the timeout flag for a retry.
      submittedQuestionIds: {},
      givenUpQuestionIds: {},
      submitRejectedIds: [],
      submitForceTimedOut: false,
      newBadges: [],
      certificateModalOpen: false,
      // The question "End the exam now?" is on screen; the countdown goes on behind it.
      endConfirmOpen: false,
      questionLanguage: this.contentLanguage || '',
      // The running attempt is a pool practice run (exam_kind 'practice'), not a counting exam.
      practiceRun: false,
    };
  },
  computed: {
    // Position (1-based) of each refused question in the exam, for the error screen.
    submitRejectedNumbers() {
      return this.submitRejectedIds
        .map(id => this.questions.findIndex(q => q.id === id) + 1)
        .filter(n => n > 0)
        .sort((a, b) => a - b);
    },
    examTitle() {
      if (this.practice) {
        return t('learning', 'Course practice exam');
      }
      const pool = String(this.poolName || '').trim();
      return pool ? t('learning', 'Prüfung: {pool}', { pool }) : t('learning', 'Exam Mode');
    },
    formattedTimeLeft() {
      if (this.timeLeftSeconds === null || this.timeLeftSeconds < 0) return '00:00';
      const m = Math.floor(this.timeLeftSeconds / 60);
      const s = this.timeLeftSeconds % 60;
      return m.toString().padStart(2, '0') + ':' + s.toString().padStart(2, '0');
    },
    timerColorClass() {
      if (!this.examDurationSeconds || this.timeLeftSeconds === null) return '';
      const pct = (this.timeLeftSeconds / this.examDurationSeconds) * 100;
      if (pct > 50) return 'timer-green';
      if (pct > 25) return 'timer-yellow';
      return 'timer-red';
    },
    snakeReady() {
      return this.screen === 'exam' && this.snakeWidth > 0 && this.snakeHeight > 0;
    },
    snakeDashoffset() {
      if (!this.examDurationSeconds || this.timeLeftSeconds === null) return 0;
      const progress = this.timeLeftSeconds / this.examDurationSeconds;
      return 1000 * (1 - progress);
    },
    snakeColorClass() {
      if (!this.examDurationSeconds || this.timeLeftSeconds === null) return '';
      const pct = (this.timeLeftSeconds / this.examDurationSeconds) * 100;
      if (pct > 50) return '';
      if (pct > 25) return 'snake-warning';
      return 'snake-danger';
    },
    currentQuestion() {
      return this.questions[this.currentQuestionIndex] || null;
    },
    answeredCount() {
      return Object.values(this.userAnswers).filter(v => v !== null && v !== undefined && v !== false).length;
    },
    progressPercentage() {
      if (!this.questions.length) return 0;
      return Math.round((this.answeredCount / this.questions.length) * 100);
    },
    timeTaken() {
      if (!this.examStartTime || !this.examEndTime) return '0:00';
      const secs = this.examEndTime - this.examStartTime;
      const m = Math.floor(secs / 60);
      const s = secs % 60;
      return m + ':' + s.toString().padStart(2, '0');
    },
    questionsPerMinute() {
      if (!this.examStartTime || !this.examEndTime) return 0;
      const mins = (this.examEndTime - this.examStartTime) / 60;
      if (mins <= 0) return this.answeredCount;
      return Math.round(this.answeredCount / mins * 10) / 10;
    },
    // The course's certificate rule, validated; null outside a certifying course.
    certificationRule() {
      const c = this.courseCertification
      if (!c || !this.courseId) return null
      const passPercent = Number(c.passPercent)
      if (!Number.isFinite(passPercent) || passPercent <= 0) return null
      return { passPercent, countsForCertificate: c.countsForCertificate !== false }
    },
    setupDescription() {
      const rule = this.certificationRule
      if (rule && rule.countsForCertificate) {
        return t('learning', 'This exam counts towards your certificate. Pass mark: {percent}%. No feedback until the end.', { percent: rule.passPercent })
      }
      if (rule) {
        return t('learning', 'This pool is not required for the certificate. No feedback until the end.')
      }
      return t('learning', 'Exam mode: no feedback until the end.')
    },
    // GitHub #47: the course's configured question count and minutes, each null when not set.
    // Only inside a course: the server applies them only to exams started there.
    configuredExamQuestions() {
      const value = this.courseId && this.examScope ? Math.floor(Number(this.examScope.questions) || 0) : 0
      return value > 0 ? value : null
    },
    configuredExamMinutes() {
      const value = this.courseId && this.examScope ? Math.floor(Number(this.examScope.minutes) || 0) : 0
      return value > 0 ? value : null
    },
    // Questions the exam card asks for: the course's configured count (never more than the pool
    // has), else the pool's eligible questions, at most 90. 0 = none known.
    examQuestionCount() {
      const total = Math.floor(Number(this.totalQuestions) || 0)
      if (total <= 0) return 0
      const configured = this.configuredExamQuestions
      return configured !== null ? Math.min(total, configured) : Math.min(total, EXAM_MAX_QUESTIONS)
    },
    examTimeLimitSeconds() {
      if (this.configuredExamMinutes !== null) {
        return this.configuredExamMinutes * 60
      }
      const minutes = Math.max(1, Math.round(this.examQuestionCount * EXAM_SECONDS_PER_QUESTION / 60))
      const cap = this.configuredExamQuestions !== null ? EXAM_SCOPE_MAX_SECONDS : EXAM_MAX_SECONDS
      return Math.min(minutes * 60, cap)
    },
    examPresets() {
      const count = this.examQuestionCount
      const minutes = this.examTimeLimitSeconds / 60
      const rule = this.certificationRule
      let meta
      const exact = this.configuredExamQuestions !== null
      if (count === 0) {
        meta = t('learning', 'No questions available')
      } else if (exact && rule) {
        // GitHub #47: the course fixed the count, so the card names it exactly.
        meta = t('learning', 'Questions: {questions} · time limit: {minutes} min · pass mark: {percent}%', { questions: count, minutes, percent: rule.passPercent })
      } else if (exact) {
        // No 720/900 scale on a card the course has sized: count and minutes only.
        meta = t('learning', 'Fragen: {questions} · Zeitlimit: {minutes} Min.', { questions: count, minutes })
      } else if (rule) {
        meta = t('learning', 'Questions: up to {questions} · time limit: {minutes} min · pass mark: {percent}%', { questions: count, minutes, percent: rule.passPercent })
      } else if (!this.courseId) {
        // GitHub #46: a pool-window exam counts for no course; no 720/900 pass mark on its card.
        meta = t('learning', 'Fragen: bis zu {questions} · Zeitlimit: {minutes} Min.', { questions: count, minutes })
      } else {
        meta = t('learning', 'Questions: up to {questions} · time limit: {minutes} min · pass mark: {score}/{max}', { questions: count, minutes, score: this.examPassScore, max: this.examMaxScore })
      }
      const presets = [{
        id: 'exam',
        kind: 'exam',
        icon: '🎯',
        title: t('learning', 'Exam'),
        meta,
        buttonLabel: t('learning', 'Start Exam'),
        questionCount: count,
        timeLimitSeconds: this.examTimeLimitSeconds,
        disabled: count === 0 || this.setupWaitSeconds > 0,
      }]
      const practiceCfg = this.poolPractice
      if (practiceCfg && this.courseId) {
        const configured = Math.max(1, Math.floor(Number(practiceCfg.questions) || 20))
        const questions = count > 0 ? Math.min(configured, Math.floor(Number(this.totalQuestions))) : configured
        const practiceMinutes = Math.max(0, Math.floor(Number(practiceCfg.minutes) || 0))
        const percent = Number(practiceCfg.passPercent) || 75
        presets.push({
          id: 'practice-run',
          kind: 'practice-run',
          icon: '📝',
          title: t('learning', 'Practice run'),
          meta: practiceMinutes > 0
            ? t('learning', 'Questions: up to {questions} · time limit: {minutes} min · pass mark: {percent}%', { questions, minutes: practiceMinutes, percent })
            : t('learning', 'Questions: up to {questions} · no time limit · pass mark: {percent}%', { questions, percent }),
          note: t('learning', 'Does not count towards the certificate. Review with explanations at the end.'),
          buttonLabel: t('learning', 'Start practice run'),
          disabled: count === 0,
        })
      }
      return presets
    },
    visiblePresets() {
      if (!this.practice) {
        return this.examPresets
      }
      const cfg = this.practiceConfig || {}
      const minutes = Number(cfg.minutes || 0)
      return [{
        id: 'practice',
        icon: '📝',
        title: t('learning', 'Course practice exam'),
        meta: minutes > 0
          ? t('learning', 'Questions: {questions} · time limit: {minutes} min · pass mark: {percent}%', { questions: cfg.questions, minutes, percent: cfg.passPercent })
          : t('learning', 'Questions: {questions} · no time limit · pass mark: {percent}%', { questions: cfg.questions, percent: cfg.passPercent }),
        buttonLabel: t('learning', 'Start practice exam'),
      }]
    },
    isTimed() {
      return this.examDurationSeconds !== null && this.examDurationSeconds > 0
    },
    // A course practice exam or a pool practice run: never counts, the server judges it.
    isPracticeAttempt() {
      return this.practice || this.practiceRun
    },
    isPracticeResult() {
      return !!this.resultsData && this.resultsData.exam_kind === 'practice'
    },
    // Review after a graded exam as the course allows it: 'full' | 'wrong' | 'score'
    reviewLevel() {
      return (this.resultsData && this.resultsData.review_level) || 'full'
    },
    reviewWithheld() {
      return !!this.resultsData && this.resultsData.review_withheld === true
    },
    // The server keeps the score of a practice attempt to itself while a graded exam runs on one
    // of its pools: no score, no verdict.
    scoreWithheld() {
      return !!this.resultsData && this.resultsData.score_percentage === null
    },
    scaledExamScore() {
      if (!this.resultsData || !this.resultsData.total_questions) {
        return 0;
      }
      // Rounded down, like the percentage: a score just below the mark must not read as reached.
      return Math.floor(this.resultsData.correct_answers * this.examMaxScore / this.resultsData.total_questions);
    },
    passedExam() {
      // Practice exams: the server decides, against the threshold stored when the attempt started.
      if (this.isPracticeResult) {
        return this.resultsData.passed === true
      }
      // GitHub #35: in a certifying course the server judges the attempt against the course's
      // pass mark — the 720/900 preset scale would contradict the certificate.
      if (this.coursePassMarkApplies) {
        return this.coursePassMark.passed === true
      }
      return this.scaledExamScore >= this.examPassScore;
    },
    // The certification block the server adds to a counting exam's completion (GitHub #35).
    certification() {
      const block = this.resultsData && this.resultsData.certification
      return block && typeof block === 'object' ? block : null
    },
    certificationApplies() {
      return !this.isPracticeResult && !!this.certification && !this.certification.error
        && this.certification.applicable === true
    },
    // The course pass mark this counting attempt is judged by, as { threshold, passed }, or null
    // for the legacy 720/900 scale. Normally the server's judgement from the certification block —
    // also when the certificate check itself failed, since the course is known to certify. When
    // the block carries no judgement but the course certifies, the same rule is applied here
    // (rounded down like ExamScore::percent() on the server), so a certifying course never shows 720/900.
    coursePassMark() {
      if (this.isPracticeResult || !this.resultsData) return null
      const c = this.certification
      if (c && typeof c.threshold === 'number' && typeof c.exam_passed === 'boolean' && (c.applicable === true || !!c.error)) {
        return { threshold: c.threshold, passed: c.exam_passed }
      }
      const rule = this.certificationRule
      if (!rule) return null
      const total = Number(this.resultsData.total_questions) || 0
      const score = total > 0 ? Math.floor((Number(this.resultsData.correct_answers) || 0) * 100 / total) : 0
      return { threshold: rule.passPercent, passed: total > 0 && score >= rule.passPercent }
    },
    coursePassMarkApplies() {
      return this.coursePassMark !== null
    },
    // GitHub #47: a counting exam the course has sized, in a course without a pass mark. Its card
    // names only questions and minutes, so the result shows the percentage and no verdict instead
    // of judging it on the 720/900 scale the card never mentioned.
    // GitHub #46: likewise every exam from the pool window, which counts for no course.
    scoreOnlyResult() {
      return !!this.resultsData && !this.isPracticeResult && !this.coursePassMarkApplies
        && (this.configuredExamQuestions !== null || !this.courseId)
    },
    usesPercentScore() {
      return this.isPracticeResult || this.coursePassMarkApplies || this.scoreOnlyResult
    },
    certificationMessage() {
      const c = this.certification
      if (!c || this.isPracticeResult) return null
      if (c.error) {
        return { type: 'info', text: t('learning', 'Your result is saved. The certificate status could not be checked right now; please look at the completion tab of the course later.') }
      }
      if (c.applicable !== true) return null
      // GitHub #92: certificate_issued only says a valid certificate exists — also an old one next
      // to a failed attempt. "Certificate issued" is for one this completion issued.
      if (c.certificate_issued && c.certificate && c.certificate.verification_id) {
        if (c.certificate_issued_now === true) {
          return { type: 'success', text: t('learning', 'Certificate issued'), verificationId: c.certificate.verification_id }
        }
        // the earlier certificate stays reachable from the note (also during a renewal)
        return { type: 'info', text: t('learning', 'Dein bisheriges Zertifikat bleibt gültig.'), verificationId: c.certificate.verification_id }
      }
      // GitHub #35: an instructor of the course (e.g. trying the exam in the student view) is never
      // certified there — a fact, not a failed issuance.
      if (c.passed && c.issuance_error === 'instructor_of_course') {
        return { type: 'info', text: t('learning', 'Passed. You lead this course, so no certificate is issued to you here.') }
      }
      if (c.passed && c.issuance_error) {
        return { type: 'warning', text: t('learning', 'You passed, but the certificate could not be issued yet — please contact your administrator.') }
      }
      if (c.passed && c.certificate && c.certificate.revoked) {
        return { type: 'error', text: t('learning', 'Your certificate for this course was revoked. Please contact your instructor.') }
      }
      // GitHub #35: the certificate expired and nothing can be issued. Since renewal opens with the
      // first reminder and stays open past the expiry until the period closes, a pass in that
      // window is issued (certificate_issued above); this is left for an expired certificate whose
      // period was closed with no open recertification period after it (e.g. a cancelled
      // assignment). The rule still reads the old exams as passed, but they renew nothing.
      const expired = !!(c.certificate && c.certificate.expired && !c.certificate.revoked)
      const expiry = expired && c.certificate.expires_at
        ? t('learning', 'Your certificate for this course expired on {date}.', { date: new Date(c.certificate.expires_at * 1000).toLocaleDateString() })
        : ''
      if (c.passed && expired) {
        return {
          type: 'warning',
          text: expiry || t('learning', 'Your certificate for this course has expired.'),
          retake: t('learning', 'Exams taken now do not renew it. A new certificate needs an open recertification period. Please contact your instructor.'),
        }
      }
      if (c.passed) {
        return null
      }
      // Not passed with an expired certificate: the renewal is under way or not open yet — the
      // block cannot tell which, so only the expiry is added to the usual verdict.
      const extra = expiry ? { expiry } : {}
      // GitHub #84: revoked, but the instructor opened a new cycle — only its exams count.
      if (c.certificate && c.certificate.revoked && c.new_cycle) {
        extra.expiry = t('learning', 'Dein Zertifikat wurde widerrufen. Deine Kursleitung hat einen neuen Zertifizierungszyklus geöffnet: Nur Prüfungen ab jetzt zählen.')
      }
      // GitHub #87: no attempt left in this cycle — no retake, the instructor decides. A pool
      // passed on its last attempt blocks nothing: the server tells nobody, and there is nothing
      // to retake on it, so no retake line at all.
      const poolPassed = !!c.exam_passed
        || (Array.isArray(c.pools) && c.pools.some(p => Number(p.pool_id) === Number(c.pool_id) && p.passed))
      const noAttemptLeft = attemptsLeft(c.attempt_policy, c.pool_id) === 0
      let retake = this.retakeText(c.attempt_policy)
      if (noAttemptLeft) {
        retake = poolPassed
          ? null
          : t('learning', 'Du hast alle Prüfungsversuche für diesen Pool verbraucht. Deine Kursleitung wurde benachrichtigt und kann einen neuen Zertifizierungszyklus öffnen.')
      }
      if (c.requirement === 'required_pools') {
        const missing = (Array.isArray(c.pools) ? c.pools : [])
          .filter(p => !p.passed)
          .map(p => p.title || t('learning', 'Pool #{id}', { id: p.pool_id }))
        // An exam on a course pool the certificate does not require counts for nothing — even a
        // passing one must not read as progress.
        if (c.counts_for_requirement === false) {
          return { type: 'info', text: t('learning', 'This pool is not required for the certificate. Still required: {pools}', { pools: missing.join(', ') }), ...extra }
        }
        if (c.exam_passed && missing.length > 0) {
          return { type: 'info', text: t('learning', 'Pool passed — still required: {pools}', { pools: missing.join(', ') }), retake, ...extra }
        }
      }
      return { type: 'warning', text: t('learning', 'Not passed yet. The pass mark is {percent}%.', { percent: c.threshold }), retake, ...extra }
    },
    /** How many of the required exams are passed, after a passed one that counts while others are open. */
    requiredProgressText() {
      const c = this.certification
      if (!c || this.isPracticeResult || c.applicable !== true || c.requirement !== 'required_pools'
        || c.exam_passed !== true || c.counts_for_requirement === false || !Array.isArray(c.pools)) return ''
      const passed = c.pools.filter(p => p.passed).length
      return passed < c.pools.length
        ? t('learning', '{passed} von {total} Pflichtprüfungen bestanden', { passed, total: c.pools.length })
        : ''
    },
    /**
     * GitHub #92: the one next step after a counting exam in a certifying course, or null (pool
     * window, practice, a failed certificate check, no guide from the course: unchanged screen).
     * - 'certificate': a valid certificate exists outside its renewal window — to the completion
     *   area (in the renewal window the existing certificate is the old one; a renewal that
     *   issues a new certificate closes the window, so an open window means "not renewed yet");
     * - 'next-pool': this pool is passed, but no certificate is ready (other required pools open,
     *   a pool the certificate does not require, a renewal still missing pools, …) — to the
     *   next open exam (`pool`), or to the exam overview when none can be started now;
     * - 'ask': no attempt left on this pool, or a pass that cannot become a certificate (revoked
     *   without a new cycle, expired without an open period, issuance failed) — a question to
     *   the instructors;
     * - 'retry': not passed with attempts left — countdown, attempts and back to the materials.
     * retake: whether "retake" is still offered (always as the quiet button after a pass).
     * After a pass the result never falls back to the old screen with "Retake Exam" as the
     * bright button.
     */
    resultGuidance() {
      if (!this.guide || this.screen !== 'results' || this.isPracticeResult) return null
      const c = this.certification
      // The certificate check failed, but the attempt reached the pass mark: the note sends the
      // learner to the completion tab, so that is the way on — not retaking a passed exam.
      if (c && c.error && c.exam_passed === true) {
        return { kind: this.guide.certificate ? 'certificate' : 'next-pool', retake: true, attemptsLine: '' }
      }
      if (!this.certificationApplies) return null
      // GitHub #35: the instructor in the student view gets no certificate; nothing to lead to.
      if (c.issuance_error === 'instructor_of_course') return null
      const cert = c.certificate && typeof c.certificate === 'object' ? c.certificate : null
      const certValid = !!cert && !cert.revoked && !cert.expired
      const poolPassed = c.exam_passed === true
        || (Array.isArray(c.pools) && c.pools.some(p => Number(p.pool_id) === Number(c.pool_id) && p.passed))
      // A valid certificate in its renewal window is not the next step after a failed attempt:
      // the renewal exam is (certificate_issued means "a valid one exists", not "issued now").
      const renewalOpen = Number(c.renewal_open_since) > 0
      const certReady = c.certificate_issued || (c.passed && certValid && !c.issuance_error)
      if (certReady && !renewalOpen && this.guide.certificate) {
        return { kind: 'certificate', retake: true, attemptsLine: '' }
      }
      if (poolPassed) {
        // a pass the certificate message sends to the people in charge (issuance failed: the
        // next check retries it, retaking does not help)
        if (c.passed && c.issuance_error && this.guide.askInstructor) {
          return { kind: 'ask', retake: false, attemptsLine: '' }
        }
        const missing = c.requirement === 'required_pools' && Array.isArray(c.pools) && c.pools.some(p => !p.passed)
        if (missing) {
          // straight to the first open exam that can still be taken; without one, to the overview
          const blocked = this.guide.blockedPools || []
          const open = c.pools.find(p => !p.passed && p.title && !blocked.includes(Number(p.pool_id))
            && attemptsLeft(c.attempt_policy, p.pool_id) !== 0)
          return { kind: 'next-pool', retake: true, attemptsLine: '', ...(open ? { pool: { id: Number(open.pool_id), label: t('learning', 'Weiter zur Prüfung: {pool}', { pool: open.title }, undefined, RAW) } } : {}) }
        }
        // revoked or expired: exams taken now renew nothing (see certificationMessage)
        if (c.passed && cert && (cert.revoked || cert.expired) && this.guide.askInstructor) {
          return { kind: 'ask', retake: false, attemptsLine: '' }
        }
        return { kind: 'next-pool', retake: true, attemptsLine: '' }
      }
      const policy = c.attempt_policy
      const left = attemptsLeft(policy, c.pool_id)
      if (left === 0) {
        return this.guide.askInstructor ? { kind: 'ask', retake: false, attemptsLine: '' } : null
      }
      let attemptsLine = ''
      if (left !== null) {
        const used = Number(policy.total_limit) - left
        attemptsLine = t('learning', 'Bisher: {failed}, {left}', {
          failed: n('learning', '%n Versuch nicht bestanden', '%n Versuche nicht bestanden', used),
          left: n('learning', '%n Versuch übrig', '%n Versuche übrig', left),
        }, undefined, RAW)
      }
      return { kind: 'retry', retake: true, attemptsLine }
    },
    // GitHub #92: the next possible start on this pool (server seconds), from the exam result
    guideNextStartAt() {
      const at = Number(this.certification?.attempt_policy?.next_start_at)
      return this.resultGuidance?.kind === 'retry' && Number.isFinite(at) && at > 0 ? at : null
    },
    waitSeconds() {
      return waitSecondsUntil(this.guideNextStartAt, this.guideNowSeconds)
    },
    waitClock() {
      return formatWaitClock(this.waitSeconds)
    },
    nextStartText() {
      return formatNextStart(this.guideNextStartAt, this.guideNowSeconds, this.clockOffsetSeconds)
    },
    // GitHub #92: the wait the Exam tab knew when this pool was opened (pass status), so the setup
    // screen does not offer a start the server refuses. The server stays the authority.
    // The later of the wait the Exam tab knew and the one the last result here named (a retake
    // from the result page: the parent's pass status predates that attempt).
    setupNextStartAt() {
      const known = [this.nextStartAt, this.retakeNextStartAt].map(Number).filter((at) => Number.isFinite(at) && at > 0)
      return known.length > 0 ? Math.max(...known) : null
    },
    // server minus browser clock for the setup countdown: the exam's own once it ran, else the parent's
    setupClockOffset() {
      return this.retakeNextStartAt !== null ? this.retakeClockOffset : (this.serverClockOffset || 0)
    },
    setupWaitKey() {
      return `${this.setupNextStartAt}|${this.setupClockOffset}`
    },
    setupWaitSeconds() {
      return waitSecondsUntil(this.setupNextStartAt, this.setupNowSeconds)
    },
    setupWaitText() {
      return waitCountdownText(this.setupWaitSeconds)
    },
    setupNextStartText() {
      return this.setupWaitSeconds > 0 ? formatNextStart(this.setupNextStartAt, this.setupNowSeconds, this.setupClockOffset) : ''
    },
    resultBannerClass() {
      if (this.scoreWithheld || this.scoreOnlyResult) return 'result-banner--neutral';
      return this.passedExam ? 'result-banner--passed' : 'result-banner--failed';
    },
    isCurrentMulti() {
      return this.currentQuestion && this.currentQuestion.question_type === 'multi';
    },
    isCurrentOpen() {
      return this.currentQuestion && this.currentQuestion.question_type === 'open';
    },
    sortedDetailedResults() {
      return [...this.detailedResults].sort((a, b) => {
        if (a.isCorrect === b.isCorrect) return 0;
        return a.isCorrect ? 1 : -1;
      });
    },
    effectiveContentLanguage() {
      return this.questionLanguage || '';
    }
  },
  watch: {
    // a started or resumed exam begins at its clock and question, not at the course header above
    screen: {
      flush: 'post',
      handler(screen) {
        this.endConfirmOpen = false
        if (screen === 'exam') this.$refs.examScreen?.scrollIntoView?.({ block: 'start' })
      },
    },
    // likewise the result, once it is there: while it loads, the page is too short to scroll
    resultsData: {
      flush: 'post',
      handler(result) {
        if (result) this.$refs.resultsScreen?.scrollIntoView?.({ block: 'start' })
      },
    },
    // the dots scroll on their own now: keep the current one in view
    currentQuestionIndex: { flush: 'post', handler: 'showCurrentDot' },
    userAnswers: { deep: true, handler: 'keepAnswersWhileRunning' },
    multiSelections: { deep: true, handler: 'keepAnswersWhileRunning' },
    openAnswerTexts: { deep: true, handler: 'keepAnswersWhileRunning' },
    pbqAnswers: { deep: true, handler: 'keepAnswersWhileRunning' },
    // GitHub #92: the setup screen counts down a wait known from the pass status and enables the
    // start locally when it is over; no re-fetch (pass status is rate-limited and evaluates).
    setupWaitKey: {
      immediate: true,
      handler() {
        this.stopSetupTimer()
        if (this.setupNextStartAt === null) return
        this.setupNowSeconds = Date.now() / 1000 + this.setupClockOffset
        if (this.setupWaitSeconds <= 0) return
        this.setupTimer = setInterval(() => {
          this.setupNowSeconds = Date.now() / 1000 + this.setupClockOffset
          if (this.setupWaitSeconds <= 0) {
            this.stopSetupTimer()
          }
        }, 1000)
      },
    },
    // GitHub #92: the countdown runs only while there is something to wait for
    guideNextStartAt: {
      immediate: true,
      handler(at) {
        this.stopGuideTimer()
        this.retryReadyAnnouncement = ''
        if (at === null) return
        this.guideNowSeconds = this.serverNowSeconds()
        if (this.waitSeconds <= 0) return
        this.guideTimer = setInterval(() => {
          this.guideNowSeconds = this.serverNowSeconds()
          if (this.waitSeconds <= 0) {
            this.stopGuideTimer()
            this.retryReadyAnnouncement = t('learning', 'Du kannst die Prüfung jetzt wiederholen.')
          }
        }, 1000)
      },
    },
    contentLanguage(newLang, oldLang) {
      if (!this.questionLanguage || this.questionLanguage === oldLang) {
        this.questionLanguage = newLang || '';
      }
    },
    questionLanguage() {
      this.refreshExamQuestionsForLanguage();
    },
    currentQuestion: {
      handler(q) {
        if (!q) return;
        useOptionalVirtuProfStore()?.updateContext({
          poolId: this.poolId,
          // GitHub #40: VirtuProf merges contexts, so a null here wiped the course a pool opened
          // from a course carries (App.vue); the question then went to the admin inbox.
          ...(this.courseId ? { courseId: this.courseId } : {}),
          questionContext: {
            questionText: q.text || q.question || '',
            answers: (q.answers || []).map(a => a.text || a),
            correctAnswerIndex: null, // NEVER send correct answer in exam mode
            explanation: null,        // NEVER send explanation in exam mode
            questionId: q.id || null,
          },
        });
      },
      immediate: true,
    },
  },
  methods: {
    shouldShowNote,
    showCurrentDot() {
      const row = this.$refs.questionDots;
      const dot = row?.children?.[this.currentQuestionIndex];
      if (dot) {
        // not scrollIntoView(): that would scroll the page as well
        row.scrollLeft += dot.getBoundingClientRect().left + dot.offsetWidth / 2
          - row.getBoundingClientRect().left - row.clientWidth / 2;
      }
    },
    emitVirtuProf(triggerId, context = {}) {
      useOptionalVirtuProfStore()?.trigger(triggerId, context);
    },
    badgeDisplayName(badge) {
      return badge?.badge_name || badge?.name || badge?.title || t('learning', 'New badge');
    },
    emitBadgeTrigger(badges) {
      if (Array.isArray(badges) && badges.length > 0) {
        this.emitVirtuProf('badge-earned', { badgeName: this.badgeDisplayName(badges[0]) });
      }
    },
    requestPayload(payload = {}) {
      const basePayload = this.courseId ? { ...payload, courseId: this.courseId } : payload;
      return this.effectiveContentLanguage ? { ...basePayload, lang: this.effectiveContentLanguage } : basePayload;
    },
    buildStatusParams(includeQuestions = false) {
      const params = {};
      if (this.effectiveContentLanguage) {
        params.lang = this.effectiveContentLanguage;
      }
      if (includeQuestions) {
        params.includeQuestions = true;
      }
      return params;
    },
    mergeFutureQuestions(translatedQuestions) {
      if (!Array.isArray(translatedQuestions) || translatedQuestions.length === 0) {
        return this.questions;
      }
      return translatedQuestions;
    },
    async refreshExamQuestionsForLanguage() {
      if (!this.session || this.screen !== 'exam') {
        return;
      }
      try {
        const r = await axios.get(
          generateUrl('/apps/learning/api/training/session/{id}', { id: this.session }),
          { params: this.buildStatusParams(true) }
        );
        if (Array.isArray(r.data?.questions)) {
          const orderedQuestions = [
            ...r.data.questions.filter(q => q.question_type === 'pbq'),
            ...r.data.questions.filter(q => q.question_type !== 'pbq'),
          ];
          this.questions = this.mergeFutureQuestions(orderedQuestions);
        }
      } catch (e) {
        // Language refresh is best-effort only.
      }
    },
    isEditableTarget(event) {
      const target = event && event.target ? event.target : null;
      if (!target || !target.tagName) return false;
      const tag = String(target.tagName).toLowerCase();
      return tag === 'input' || tag === 'textarea' || target.isContentEditable;
    },
    // Enter on a focused button, link, select or role=button control (answer button, nav dot,
    // "End Exam") belongs to that control. The window hotkey must not preventDefault() its
    // native click and then skip the question (audit 2026-11). Only for keyboard focus: after a
    // mouse click on "Skip" or an answer the button keeps focus, and Enter there must still
    // confirm / advance instead of skipping again or unselecting the answer.
    isActivatableTarget(event) {
      if (this.focusFromPointer) return false;
      const target = event && event.target ? event.target : null;
      if (!target || typeof target.closest !== 'function') return false;
      return target.closest('button, a[href], select, summary, [role="button"]') !== null;
    },
    markPointerFocus() {
      this.focusFromPointer = true;
    },
    handleExamHotkeys(event) {
      if (event && event.key === 'Tab') this.focusFromPointer = false;
      if (this.screen !== 'exam' || !this.currentQuestion || this.isLoading || this.endConfirmOpen) return;
      if (this.isEditableTarget(event)) return;

      const key = String(event.key || '');
      if (key === 'Enter') {
        if (event.defaultPrevented || this.isActivatableTarget(event)) return;
        event.preventDefault();
        if (this.lockDenied) return;
        if (this.isCurrentOpen) {
          this.submitOpenExamAnswer();
          return;
        }
        if (this.isCurrentMulti) {
          const qId = this.currentQuestion.id;
          const selected = this.multiSelections[qId] || [];
          if (selected.length > 0) {
            this.confirmMultiAnswer();
          } else {
            this.skipQuestion();
          }
          return;
        }

        const currentValue = this.userAnswers[this.currentQuestion.id];
        if (currentValue === undefined) {
          this.skipQuestion();
        } else {
          this.advanceToNext();
        }
        return;
      }

      if (!/^[1-8]$/.test(key) || this.isCurrentOpen || this.lockDenied) return;
      const answerIndex = Number(key) - 1;
      const answers = Array.isArray(this.currentQuestion.answers) ? this.currentQuestion.answers : [];
      if (answerIndex < 0 || answerIndex >= answers.length) return;
      event.preventDefault();
      this.answerQuestion(answers[answerIndex].id);
    },
    questionImageUrl(id) {
      return generateUrl('/apps/learning/api/questions/' + id + '/image');
    },
    updateSnakeDimensions() {
      if (this.$refs.questionCard) {
        this.snakeWidth = this.$refs.questionCard.offsetWidth;
        this.snakeHeight = this.$refs.questionCard.offsetHeight;
      }
    },
    cleanupSnake() {
      if (this.resizeObserver) {
        this.resizeObserver.disconnect();
        this.resizeObserver = null;
      }
      this.snakeWidth = 0;
      this.snakeHeight = 0;
    },
    async startExam(preset = null) {
      this.isLoading = true;
      try {
        const resolvedPreset = preset || this.visiblePresets[0];
        const isPracticeRun = !this.practice && resolvedPreset.kind === 'practice-run';
        let r
        if (isPracticeRun) {
          // GitHub #35: examKind is what makes the server start a practice run instead of a
          // counting exam; the course's practice rules decide length, time and pass mark.
          r = await axios.post(generateUrl('/apps/learning/api/training/start'), this.requestPayload({ poolId: this.poolId, mode: 'exam', examKind: 'practice' }));
        } else if (this.practice) {
          const lang = this.effectiveContentLanguage
          r = await axios.post(
            generateUrl('/apps/learning/api/courses/{courseId}/practice-exam/start', { courseId: this.courseId }),
            lang ? { lang } : {}
          )
        } else {
          const params = { poolId: this.poolId, mode: 'exam' };
          if (resolvedPreset.questionCount > 0) {
            params.limit = resolvedPreset.questionCount;
          }
          params.timeLimitSeconds = resolvedPreset.timeLimitSeconds;
          r = await axios.post(generateUrl('/apps/learning/api/training/start'), this.requestPayload(params));
        }
        this.session = r.data.session_id;
        const questions = r.data.questions;
        this.practiceRun = !this.practice && (isPracticeRun || r.data.exam_kind === 'practice');

        if (!questions.length) {
          showError(t('learning', 'No questions available'));
          this.isLoading = false;
          return;
        }

        this.questions = [
          ...questions.filter(q => q.question_type === 'pbq'),
          ...questions.filter(q => q.question_type !== 'pbq'),
        ];
        this.currentQuestionIndex = 0;
        this.userAnswers = {};
        this.openAnswerTexts = {};
        this.multiSelections = {};
        this.pbqAnswers = {};
        this.submittedQuestionIds = {};
        this.givenUpQuestionIds = {};
        this.submitRejectedIds = [];
        this.submitForceTimedOut = false;
        this.resultFetchFailed = false;
        this.detailedResults = [];
        this.resultsData = null;
        this.resumedFromServer = !!r.data.resumed;
        // null/0 from the server = untimed (practice exams only); presets always carry a limit.
        this.examDurationSeconds = r.data.time_limit_seconds
          ? Number(r.data.time_limit_seconds)
          : (this.isPracticeAttempt ? null : Number(resolvedPreset.timeLimitSeconds));
        this.examDeadlineAt = Number(r.data.exam_deadline_at || 0) || null;
        const serverNow = Number(r.data.server_time || Math.floor(Date.now() / 1000));
        this.clockOffsetSeconds = r.data.server_time ? Number(r.data.server_time) - Date.now() / 1000 : 0;
        this.timeLeftSeconds = this.examDeadlineAt
          ? Math.max(0, this.examDeadlineAt - serverNow)
          : this.examDurationSeconds;
        if (this.examDurationSeconds === null) {
          this.timeLeftSeconds = null;
        }
        this.examStartTime = Number(r.data.started_at || serverNow);
        this.examEndTime = null;
        this.attemptNo = Number(r.data.attempt_no || 0) || null;
        if (r.data.answered && typeof r.data.answered === 'object') {
          this.restoreAnsweredState(r.data.answered);
        }
        this.startExamLock();
        // Only the tab that answers the exam takes kept answers back (a read-only tab would
        // consume them while the answering tab may still need them).
        if (!this.lockDenied) {
          this.restorePendingAnswers();
        }
        this.currentQuestionIndex = this.findFirstUnansweredIndex();

        // Untimed: no countdown at all — the timer would read 0 left and auto-submit after 1 s.
        if (this.isTimed) {
          this.startTimer();
        }
        this.startStatusPolling();
        this.screen = 'exam';
        useOptionalVirtuProfStore()?.setExamMode(true);
        this.$nextTick(() => {
          this.updateSnakeDimensions();
          if (typeof ResizeObserver !== 'undefined') {
            this.resizeObserver = new ResizeObserver(() => this.updateSnakeDimensions());
            if (this.$refs.questionCard) {
              this.resizeObserver.observe(this.$refs.questionCard);
            }
          }
        });
      } catch (e) {
        const serverError = e.response?.data?.error
        // Codeberg #9 follow-up: the one start error learners cannot fix themselves — say so.
        if (this.practice && serverError === 'No required pools in this course') {
          showError(t('learning', 'This practice exam uses required pools only, but none is marked required yet. Please ask your instructor.'));
        } else if (serverError === 'exam_attempts_exhausted') {
          // GitHub #87: the course's total limit for this cycle is used up on this pool.
          showError(t('learning', 'Du hast alle Prüfungsversuche für diesen Pool verbraucht. Deine Kursleitung wurde benachrichtigt und kann einen neuen Zertifizierungszyklus öffnen.'));
        } else if (serverError === 'Exam attempt limit reached for the last 24 hours') {
          showError(t('learning', 'Das Limit an Prüfungsversuchen für die letzten 24 Stunden ist erreicht. Bitte versuche es später erneut.'));
        } else if (serverError === 'Exam cooldown active') {
          showError(t('learning', 'Zwischen zwei Prüfungsversuchen gilt eine Wartezeit. Bitte versuche es später erneut.'));
        } else if (serverError === 'Exam timed out') {
          // Audit #181: the previous exam's time is up, but its grace period for the last answers
          // is still running — a start a few seconds later succeeds.
          showError(t('learning', 'Your previous exam has just run out of time. Please try again in a moment.'));
        } else if (serverError === 'An exam on this pool is already running in another course context') {
          // GitHub #35: a running exam counts for the course it was started in, so the server
          // resumes it only there.
          showError(t('learning', 'An exam on this pool is already running in another course or outside a course. Finish it where you started it, or wait until its time is up.'));
        } else {
          showError(modeClosedMessage(e) || requiredContentMessage(e) || serverError || t('learning', 'Failed to start exam'));
        }
      } finally {
        this.isLoading = false;
      }
    },
    restoreAnsweredState(answeredMap) {
      const normalized = {};
      const restoredOpenTexts = {};
      const restoredMulti = {};
      const restoredPbq = {};

      for (const [qIdRaw, value] of Object.entries(answeredMap)) {
        const qId = Number(qIdRaw);
        if (value === null || value === undefined) {
          normalized[qId] = null;
          continue;
        }
        if (Array.isArray(value)) {
          const ids = value.map(v => Number(v)).filter(v => Number.isInteger(v));
          normalized[qId] = ids;
          restoredMulti[qId] = ids.slice();
          continue;
        }
        if (typeof value === 'object' && value.answerText) {
          const text = String(value.answerText);
          normalized[qId] = { answerText: text };
          restoredOpenTexts[qId] = text;
          continue;
        }
        if (typeof value === 'object' && value.pbq) {
          normalized[qId] = 'pbq_submitted';
          restoredPbq[qId] = value.answers && typeof value.answers === 'object' ? value.answers : {};
          continue;
        }
        normalized[qId] = Number(value);
      }

      this.userAnswers = normalized;
      this.openAnswerTexts = restoredOpenTexts;
      this.multiSelections = restoredMulti;
      this.pbqAnswers = restoredPbq;
    },
    pendingKey() {
      return this.session ? `learning_exam_pending_${getCurrentUser()?.uid || ''}_${this.session}` : null;
    },
    // The answers reach the server only with the submission. Until then they are kept on this
    // device after every change, so that a reload, a crash or leaving the error screen does not
    // lose them; the same session, resumed, takes them back.
    savePendingAnswers() {
      const key = this.pendingKey();
      if (!key) {
        this.pendingSaveFailed = true;
        return;
      }
      const pending = { userAnswers: {}, multiSelections: {}, openAnswerTexts: {}, pbqAnswers: {} };
      for (const q of this.questions) {
        // Answers the learner chose to leave out after a refusal are not taken back later.
        if (this.submittedQuestionIds[q.id] || this.givenUpQuestionIds[q.id]) continue;
        for (const field of Object.keys(pending)) {
          if (this[field][q.id] !== undefined && this[field][q.id] !== null) {
            pending[field][q.id] = this[field][q.id];
          }
        }
      }
      try {
        localStorage.setItem(key, JSON.stringify(pending));
        this.pendingSaveFailed = false;
      } catch (_e) {
        // Storage full or blocked: the answers stay in this tab only, and the error screen says so.
        this.pendingSaveFailed = true;
      }
    },
    keepAnswersWhileRunning() {
      // Only the tab that answers the exam writes: a read-only tab would overwrite its answers.
      if (this.screen !== 'exam' || this.lockDenied || this.lockedAtDeadline) return;
      this.savePendingAnswers();
    },
    clearPendingAnswers() {
      const key = this.pendingKey();
      if (!key) return;
      try {
        localStorage.removeItem(key);
      } catch (_e) { /* intentional */ }
    },
    // Takes back the answers kept for this session, only where the server stored none. Kept
    // answers of other sessions stay: the learner may resume those exams later.
    restorePendingAnswers() {
      const key = this.pendingKey();
      if (!key) return;
      let pending;
      try {
        // Read only: a confirmed completion or an abort removes them (clearPendingAnswers), so a
        // tab closed after restoring, or taken over in the background, loses nothing.
        pending = JSON.parse(localStorage.getItem(key) || 'null');
      } catch (_e) {
        return;
      }
      if (!pending || typeof pending !== 'object') return;
      const fields = ['userAnswers', 'multiSelections', 'openAnswerTexts', 'pbqAnswers'];
      for (const q of this.questions) {
        // An answer the server stored wins. A question with only a draft (e.g. a changed PBQ
        // answer that was not confirmed, which the failed submission sent anyway) comes back too.
        if (this.userAnswers[q.id] !== undefined) continue;
        for (const field of fields) {
          if (pending[field] && typeof pending[field] === 'object' && pending[field][q.id] !== undefined) {
            this[field][q.id] = pending[field][q.id];
          }
        }
      }
    },
    findFirstUnansweredIndex() {
      if (!Array.isArray(this.questions) || this.questions.length === 0) return 0;
      for (let i = 0; i < this.questions.length; i++) {
        const qId = this.questions[i].id;
        if (this.userAnswers[qId] === undefined) {
          return i;
        }
      }
      return 0;
    },

    startTimer() {
      if (this.timerInterval) clearInterval(this.timerInterval);
      this.timerInterval = setInterval(() => {
        if (this.examDeadlineAt) {
          const now = Math.floor(this.serverNowSeconds());
          this.timeLeftSeconds = Math.max(0, this.examDeadlineAt - now);
        } else if (this.timeLeftSeconds > 0) {
          this.timeLeftSeconds -= 1;
        }

        // Submit a few seconds early: the batch must reach the server before its grace period
        // after the deadline runs out (2026-11 audit H4).
        if (this.timeLeftSeconds <= EXAM_AUTO_SUBMIT_LEAD_SECONDS) {
          if (this.lockDenied || this.lockedAtDeadline) {
            // Audit #36: the read-only tab holds none of the answers. It must not submit an
            // empty batch and complete the session under the answering tab; it waits for the
            // result instead (the server closes the exam after its grace period). The answering
            // tab frees the lock once its result is in, so this tab stops claiming it: taking it
            // over would let the next tick complete the exam before that batch has landed.
            if (!this.lockedAtDeadline) {
              this.lockedAtDeadline = true;
              this.stopLockHeartbeat();
            }
            this.pollStatusWhileLocked();
          } else {
            this.finishExam({ forceTimedOut: true });
          }
        } else {
          this.timeLeftSeconds = Math.max(0, this.timeLeftSeconds);
        }
      }, 1000);
    },
    serverNowSeconds() {
      return Date.now() / 1000 + (this.clockOffsetSeconds || 0);
    },
    pollStatusWhileLocked() {
      const now = Date.now();
      if (now - this.lastLockedStatusPollAt < 5000) return;
      this.lastLockedStatusPollAt = now;
      this.refreshSessionStatus();
    },
    lockKey() {
      return this.session ? `learning_exam_lock_${this.session}` : null
    },
    claimLock() {
      if (this.lockedAtDeadline) return false
      const key = this.lockKey()
      if (!key || !this.tabLockId) return true
      const now = Date.now()
      const raw = localStorage.getItem(key)
      if (raw) {
        try {
          const parsed = JSON.parse(raw)
          if (parsed.tabId !== this.tabLockId && (now - Number(parsed.ts || 0)) < 15000) {
            this.lockDenied = true
            return false
          }
        } catch (_e) { /* intentional */ }
      }
      localStorage.setItem(key, JSON.stringify({ tabId: this.tabLockId, ts: now }))
      const takenOver = this.lockDenied
      this.lockDenied = false
      // This tab was read-only and now answers the exam (the other tab was closed): it takes
      // back the answers a failed submission there kept, as a fresh start would.
      if (takenOver && this.screen === 'exam') {
        this.restorePendingAnswers()
        this.currentQuestionIndex = this.findFirstUnansweredIndex()
      }
      return true
    },
    startExamLock() {
      this.tabLockId = this.tabLockId || `tab_${Math.random().toString(36).slice(2)}_${Date.now()}`
      this.claimLock()
      if (this.lockHeartbeat) clearInterval(this.lockHeartbeat)
      this.lockHeartbeat = setInterval(() => this.claimLock(), 5000)
    },
    stopLockHeartbeat() {
      if (this.lockHeartbeat) {
        clearInterval(this.lockHeartbeat)
        this.lockHeartbeat = null
      }
    },
    // A reload or a closed tab never unmounts the component. Without this the reloaded page
    // finds the lock of its own predecessor and stays read-only for up to 15 seconds. The
    // heartbeat keeps running: a page restored from the back/forward cache claims it again.
    removeOwnLock() {
      const key = this.lockKey()
      if (!key || !this.tabLockId) return
      const raw = localStorage.getItem(key)
      if (!raw) return
      try {
        const parsed = JSON.parse(raw)
        if (parsed.tabId === this.tabLockId) {
          localStorage.removeItem(key)
        }
      } catch (_e) { /* intentional */ }
    },
    releaseExamLock() {
      this.stopLockHeartbeat()
      this.removeOwnLock()
    },
    startStatusPolling() {
      if (this.statusPollTimer) clearInterval(this.statusPollTimer)
      this.statusPollTimer = setInterval(() => this.refreshSessionStatus(), 15000)
    },
    stopStatusPolling() {
      if (this.statusPollTimer) {
        clearInterval(this.statusPollTimer)
        this.statusPollTimer = null
      }
    },
    async refreshSessionStatus() {
      if (!this.session || this.screen !== 'exam') return
      try {
        const r = await axios.get(
          generateUrl('/apps/learning/api/training/session/{id}', { id: this.session }),
          { params: this.buildStatusParams(false) }
        )
        const s = r.data || {}
        if (typeof s.server_time === 'number') {
          // Keep the countdown on the server's clock; the next tick would otherwise overwrite
          // remaining_seconds with the local clock again (audit #181).
          this.clockOffsetSeconds = s.server_time - Date.now() / 1000
        }
        if (typeof s.remaining_seconds === 'number') {
          this.timeLeftSeconds = s.remaining_seconds
        }
        if (s.completed) {
          await this.fetchCompletedResultOnly(!!s.timed_out)
        }
      } catch (_e) { /* intentional */ }
    },
    async fetchCompletedResultOnly(forceTimedOut = false) {
      if (this.timerInterval) {
        clearInterval(this.timerInterval)
        this.timerInterval = null
      }
      this.stopStatusPolling()
      // The server already closed the session: kept answers can never be sent. Drop them before
      // the lock is released, so no other tab takes the exam over and restores them meanwhile.
      this.clearPendingAnswers()
      this.releaseExamLock()
      this.examEndTime = Math.floor(Date.now() / 1000)
      this.screen = 'results'
      useOptionalVirtuProfStore()?.setExamMode(false);
      this.isLoading = true
      this.resultFetchFailed = false
      this.submitForceTimedOut = !!forceTimedOut
      try {
        const cr = await axios.post(generateUrl('/apps/learning/api/training/complete'), this.requestPayload({ sessionId: this.session }))
        this.resultsData = cr.data
        this.resultsData.timed_out = !!(cr.data.timed_out || forceTimedOut)
      } catch {
        // No invented result: the server stored one, the learner can fetch it again.
        this.resultsData = null
        this.resultFetchFailed = true
        this.screen = 'submit-error'
      } finally {
        this.isLoading = false
      }
    },

    isAnswerSelected(answerId) {
      const qId = this.currentQuestion.id;
      if (this.isCurrentOpen) return false;
      if (this.isCurrentMulti) {
        return this.multiSelections[qId] && this.multiSelections[qId].includes(answerId);
      }
      return this.userAnswers[qId] === answerId;
    },
    answerQuestion(answerId) {
      if (this.isCurrentMulti) {
        if (this.lockDenied) return
        // Toggle multi-select
        const qId = this.currentQuestion.id;
        if (!this.multiSelections[qId]) {
          this.multiSelections[qId] = [];
        }
        const idx = this.multiSelections[qId].indexOf(answerId);
        if (idx >= 0) {
          this.multiSelections[qId].splice(idx, 1);
        } else {
          this.multiSelections[qId].push(answerId);
        }
        return; // Don't auto-advance for multi
      }
      this.userAnswers[this.currentQuestion.id] = answerId;
      this.advanceToNext();
    },
    submitOpenExamAnswer() {
      if (this.lockDenied) return;
      const qId = this.currentQuestion.id;
      const text = (this.openAnswerTexts[qId] || '').trim();
      if (!text) return;
      this.userAnswers[qId] = { answerText: text };
      this.advanceToNext();
    },
    confirmMultiAnswer() {
      if (this.lockDenied) return;
      const qId = this.currentQuestion.id;
      // Store the multi selection as the answer
      this.userAnswers[qId] = this.multiSelections[qId].slice();
      this.advanceToNext();
    },

    skipQuestion() {
      if (this.lockDenied) return;
      if (this.userAnswers[this.currentQuestion.id] === undefined) {
        this.userAnswers[this.currentQuestion.id] = null;
      }
      this.advanceToNext();
    },

    advanceToNext() {
      // Find next unanswered question
      for (let i = 1; i <= this.questions.length; i++) {
        const idx = (this.currentQuestionIndex + i) % this.questions.length;
        const qId = this.questions[idx].id;
        if (this.userAnswers[qId] === undefined) {
          this.currentQuestionIndex = idx;
          return;
        }
      }
      // Every question was seen. Skipped ones come round again; only an exam without open
      // questions is submitted by itself.
      for (let i = 1; i <= this.questions.length; i++) {
        const idx = (this.currentQuestionIndex + i) % this.questions.length;
        if (this.userAnswers[this.questions[idx].id] === null) {
          if (idx === this.currentQuestionIndex) {
            // The last open question was skipped again: the learner decides whether to stop here.
            this.confirmEndExam();
          } else {
            this.currentQuestionIndex = idx;
          }
          return;
        }
      }
      if (Object.keys(this.userAnswers).length >= this.questions.length) {
        this.finishExam();
      }
    },

    jumpToQuestion(index) {
      this.currentQuestionIndex = index;
    },

    confirmEndExam() {
      if (this.isLoading || this.lockDenied) {
        return;
      }
      this.endConfirmOpen = true;
    },

    confirmAbortExam() {
      if (this.isLoading || this.lockDenied) {
        return;
      }
      // Audit #31: an aborted counting exam is kept as a used attempt (the attempt limit and the
      // cooldown apply); only a practice attempt is discarded.
      const shouldAbort = window.confirm(this.isPracticeAttempt
        ? t('learning', 'Abort the exam? Your progress will be discarded and no result will be saved.')
        : t('learning', 'Abort the exam? It still counts as an attempt: your answers are not submitted, and the limits for retaking the exam apply.')
      );
      if (shouldAbort) {
        this.abortExam();
      }
    },

    retrySubmission() {
      if (this.resultFetchFailed) {
        return this.fetchCompletedResultOnly(this.submitForceTimedOut);
      }
      return this.finishExam({ forceTimedOut: this.submitForceTimedOut });
    },

    async finishExam({ forceTimedOut = false } = {}) {
      // Audit #36: only the tab holding the exam lock (and the answers) may complete it.
      if (this.isLoading || this.lockDenied || this.lockedAtDeadline) return;
      if (this.timerInterval) {
        clearInterval(this.timerInterval);
        this.timerInterval = null;
      }
      this.stopStatusPolling();
      // The exam lock is kept until the result is in: after a failed submission this tab still
      // holds the answers and must be able to send them again.
      if (this.screen === 'exam') {
        this.examEndTime = Math.floor(Date.now() / 1000);
      }
      this.isLoading = true;
      this.submitForceTimedOut = !!forceTimedOut;
      this.submitRejectedIds = [];
      // The result screen shows the loading state; its result appears only once the server sent one.
      this.screen = 'results';
      useOptionalVirtuProfStore()?.setExamMode(false);

      let cr;
      let batchTimedOut = false;
      try {
        // Collect the answers the server has not stored yet
        const batchAnswers = [];
        for (const q of this.questions) {
          if (this.submittedQuestionIds[q.id] || this.givenUpQuestionIds[q.id]) continue;
          if (q.question_type === 'pbq') {
            const pbqAns = this.pbqAnswers[q.id];
            if (pbqAns) batchAnswers.push({ questionId: q.id, pbqAnswers: pbqAns });
            continue;
          }
          const answer = this.userAnswers[q.id];
          if (answer !== null && answer !== undefined) {
            if (answer && typeof answer === 'object' && answer.answerText) {
              batchAnswers.push({ questionId: q.id, answerText: answer.answerText });
            } else if (Array.isArray(answer)) {
              batchAnswers.push({ questionId: q.id, answerIds: answer });
            } else {
              batchAnswers.push({ questionId: q.id, answerId: answer });
            }
          }
        }

        // Submit the answers in parts the server accepts (exam mode: no correct answers returned)
        const rejected = [];
        let sessionClosed = false;
        for (let i = 0; i < batchAnswers.length; i += EXAM_BATCH_MAX_ANSWERS) {
          const part = batchAnswers.slice(i, i + EXAM_BATCH_MAX_ANSWERS);
          let br;
          try {
            br = await axios.post(generateUrl('/apps/learning/api/training/submitBatch'), {
              sessionId: this.session,
              answers: part,
              ...(this.effectiveContentLanguage ? { lang: this.effectiveContentLanguage } : {}),
            });
          } catch (submitErr) {
            if (submitErr.response?.status === 409 && submitErr.response?.data?.timed_out) {
              batchTimedOut = true;
              break;
            }
            // Closed in the meantime (e.g. while a retry was pending): complete returns the
            // stored result.
            if (submitErr.response?.status === 400 && submitErr.response?.data?.error === 'Session already completed') {
              sessionClosed = true;
              break;
            }
            throw submitErr;
          }
          // The server answers per entry; an entry with an error was not stored. "Already
          // answered" means an earlier submission stored it.
          const refused = new Set();
          for (const entry of (Array.isArray(br?.data) ? br.data : [])) {
            if (entry && entry.error && entry.error !== 'Already answered') {
              refused.add(Number(entry.questionId));
            }
          }
          for (const a of part) {
            if (refused.has(Number(a.questionId))) {
              rejected.push(Number(a.questionId));
            } else {
              this.submittedQuestionIds[a.questionId] = true;
            }
          }
        }

        if (rejected.length > 0 && !batchTimedOut && !sessionClosed) {
          // Do not complete: the refused answers would silently count as unanswered.
          this.submitRejectedIds = rejected;
          this.savePendingAnswers();
          this.screen = 'submit-error';
          return;
        }

        // Complete session — server returns review data for exam sessions
        cr = await axios.post(generateUrl('/apps/learning/api/training/complete'), this.requestPayload({ sessionId: this.session }));
      } catch (e) {
        // No result is shown that the server did not return: the answers stay in this tab and
        // the learner can send them again (the server ignores answers it already stored).
        showError(t('learning', 'Your answers could not be submitted. They are kept in this tab and the exam is not finished yet. Please try again.'));
        this.savePendingAnswers();
        this.screen = 'submit-error';
        return;
      } finally {
        this.isLoading = false;
      }

      this.releaseExamLock();
      this.clearPendingAnswers();
      this.resultsData = cr.data;
      this.resultsData.timed_out = !!(cr.data.timed_out || batchTimedOut || forceTimedOut);

      try {

        // Build detailed results from server review data
        const reviewMap = {};
        if (cr.data.review) {
          for (const r of cr.data.review) {
            reviewMap[r.questionId] = r;
          }
        }

        const results = [];
        for (const q of this.questions) {
          const answer = this.userAnswers[q.id];
          const rv = reviewMap[q.id];
          let userAnswerText = null;
          const isOpen = q.question_type === 'open';
          if (isOpen && answer && typeof answer === 'object' && answer.answerText) {
            userAnswerText = answer.answerText;
          } else if (Array.isArray(answer)) {
            const texts = answer.map(aid => {
              const a = q.answers.find(a => a.id === aid);
              return a ? a.text : '';
            }).filter(Boolean);
            userAnswerText = texts.join(', ');
          } else if (answer) {
            const userAnswer = q.answers.find(a => a.id === answer);
            userAnswerText = userAnswer ? userAnswer.text : null;
          }
          // A course may withhold the correct answers (review level 'wrong'): the entry then has none.
          const correctText = rv && Array.isArray(rv.correct_answer_texts) ? rv.correct_answer_texts.join(', ') : '';

          let answerDetails = null;
          if (rv && rv.answers) {
            answerDetails = rv.answers.map(a => ({
              text: a.text,
              isCorrect: a.is_correct,
              wasSelected: a.was_selected,
            }));
          }
          results.push({
            questionText: rv ? rv.questionText : q.text,
            scenario: rv && rv.scenario ? rv.scenario : (q.scenario || null),
            userAnswerText: userAnswerText,
            correctAnswerText: correctText,
            isCorrect: rv ? rv.is_correct : false,
            isMulti: rv ? rv.questionType === 'multi' : q.question_type === 'multi',
            isOpen: isOpen,
            // A PBQ review entry carries the server's points; without one the PBQ was not answered.
            isPbq: q.question_type === 'pbq' || !!(rv && rv.is_pbq),
            pbqPoints: rv && rv.is_pbq ? (rv.pbq_points ?? 0) : null,
            pbqMaxPoints: rv && rv.is_pbq ? (rv.pbq_max_points ?? 0) : null,
            answerDetails: answerDetails,
            answersWithheld: !!(rv && rv.answers_withheld),
            explanation: rv && rv.explanation ? rv.explanation : null,
            // #66: feedback per option, background, takeaway — practice reviews only
            richFeedback: rv && rv.rich_feedback ? rv.rich_feedback : null,
            reviewAnswers: rv && rv.answers ? rv.answers.map(a => ({ id: a.id, text: a.text })) : [],
            selectedIds: rv && Array.isArray(rv.user_answer_ids) ? rv.user_answer_ids : [],
            // Audit #239: the attempt payload never carries the note; the server review adds it
            // after completion, and only when it is marked visible.
            instructorNote: rv && rv.instructor_note ? rv.instructor_note : null,
            noteVisible: !!(rv && rv.instructor_note),
          });
        }
        this.detailedResults = results;
        if (this.resultsData && this.resultsData.score_percentage >= 90) {
          celebratePerfectSession();
        }
        if (this.resultsData && !this.scoreWithheld && this.resultsData.score_percentage < 60) {
          this.emitVirtuProf('exam-low-score');
        }
        // TRIG-01: If server auto-generated a weakness note (score <70%), show VirtuProf hint
        if (cr.data.auto_note && cr.data.auto_note.generated && cr.data.auto_note.path) {
          this.emitVirtuProf('exam-note-generated', { notePath: cr.data.auto_note.path });
        }
        // countUp animation
        this.$nextTick(() => {
          if (this.$refs.examScoreNumber && this.resultsData && !this.scoreWithheld) {
            countUp(this.$refs.examScoreNumber, this.usesPercentScore ? this.resultsData.score_percentage : this.scaledExamScore, 1200);
          }
        });
        // Show badge unlocks
        if (cr.data.newly_earned_badges && cr.data.newly_earned_badges.length > 0) {
          this.newBadges = cr.data.newly_earned_badges;
          this.emitBadgeTrigger(cr.data.newly_earned_badges);
        }
      } catch (e) {
        // The server's result stays on screen; only the review details could not be built.
        showError(t('learning', 'Failed to process results'));
      }
    },

    submitWithoutRejected() {
      for (const id of this.submitRejectedIds) {
        this.givenUpQuestionIds[id] = true;
      }
      this.finishExam({ forceTimedOut: this.submitForceTimedOut });
    },

    async abortExam() {
      if (this.timerInterval) {
        clearInterval(this.timerInterval);
        this.timerInterval = null;
      }
      this.stopStatusPolling();
      this.releaseExamLock();
      this.clearPendingAnswers();
      useOptionalVirtuProfStore()?.setExamMode(false);
      if (this.session) {
        try {
          await axios.post(generateUrl('/apps/learning/api/training/abort'), { sessionId: this.session });
        } catch (_e) { /* intentional */ }
      }
      this.$emit('back');
    },

    // The enforced retake rules (ExamAttemptPolicy on the server), stated plainly.
    retakeText(policy) {
      if (!policy) return '';
      if (Number(policy.cooldown_minutes) > 0) {
        return t('learning', 'You can retake the exam. Attempts per pool in this course in 24 hours: at most {limit}. Minimum gap between two attempts (minutes): {minutes}.', { limit: policy.limit_per_day, minutes: policy.cooldown_minutes });
      }
      return t('learning', 'You can retake the exam. Attempts per pool in this course in 24 hours: at most {limit}.', { limit: policy.limit_per_day });
    },
    stopSetupTimer() {
      if (this.setupTimer) {
        clearInterval(this.setupTimer);
        this.setupTimer = null;
      }
    },
    stopGuideTimer() {
      if (this.guideTimer) {
        clearInterval(this.guideTimer);
        this.guideTimer = null;
      }
    },
    retakeExam() {
      // Not while the answers are being sent: the session and its answers are still needed.
      if (this.isLoading) return;
      // GitHub #92 (review): the setup screen keeps the wait this result named (also after a
      // pass: the cooldown applies to every counting attempt), with this exam's clock offset.
      const resultNext = Number(this.certification?.attempt_policy?.next_start_at);
      this.retakeClockOffset = this.clockOffsetSeconds || 0;
      this.retakeNextStartAt = Number.isFinite(resultNext) && resultNext > 0 ? resultNext : null;
      this.certificateModalOpen = false;
      this.stopGuideTimer();
      this.cleanupSnake();
      this.screen = 'setup';
      this.session = null;
      this.questions = [];
      this.userAnswers = {};
      this.multiSelections = {};
      this.openAnswerTexts = {};
      this.pbqAnswers = {};
      this.submittedQuestionIds = {};
      this.givenUpQuestionIds = {};
      this.submitRejectedIds = [];
      this.submitForceTimedOut = false;
      this.resultFetchFailed = false;
      this.resultsData = null;
      this.detailedResults = [];
      this.examDeadlineAt = null;
      this.clockOffsetSeconds = 0;
      this.lastLockedStatusPollAt = 0;
      this.examDurationSeconds = null;
      this.attemptNo = null;
      this.resumedFromServer = false;
      this.practiceRun = false;
      this.lockDenied = false;
      this.lockedAtDeadline = false;
      this.stopStatusPolling();
      this.releaseExamLock();
      if (this.timerInterval) clearInterval(this.timerInterval);
      this.timerInterval = null;
      this.timeLeftSeconds = null;
    },
  },
  mounted() {
    window.addEventListener('keydown', this.handleExamHotkeys);
    window.addEventListener('pointerdown', this.markPointerFocus, true);
    window.addEventListener('pagehide', this.removeOwnLock);
    this.emitVirtuProf('exam-first-start');
  },

  beforeUnmount() {
    useOptionalVirtuProfStore()?.setExamMode(false);
    useOptionalVirtuProfStore()?.updateContext({ questionContext: null });
    window.removeEventListener('keydown', this.handleExamHotkeys);
    window.removeEventListener('pointerdown', this.markPointerFocus, true);
    window.removeEventListener('pagehide', this.removeOwnLock);
    if (this.timerInterval) clearInterval(this.timerInterval);
    this.stopGuideTimer();
    this.stopSetupTimer();
    this.stopStatusPolling();
    this.releaseExamLock();
    this.cleanupSnake();
  },
};
</script>

<style scoped>
.exam-mode { max-width: 900px; margin: 0 auto; }
/* GitHub #92: the next step after a result */
.result-guidance { margin-top: 16px; }
.result-guidance__attempts,
.result-guidance__wait { text-align: center; margin: 4px 0; color: var(--color-main-text); }
.result-guidance__wait { font-variant-numeric: tabular-nums; color: var(--color-text-maxcontrast); }
.setup-wait { font-variant-numeric: tabular-nums; }
.timer-display.timer-untimed { font-size: 18px; font-weight: 600; color: var(--color-text-maxcontrast); }
.review-explanation { margin-top: 8px; padding: 8px 10px; border-radius: 8px; background: var(--color-background-hover); font-size: 14px; line-height: 1.5; white-space: pre-wrap; }

.exam-title { font-size: 28px; font-weight: 700; text-align: center; margin-bottom: 8px; color: var(--color-main-text); }
.exam-description { text-align: center; color: var(--color-text-maxcontrast); margin-bottom: 32px; font-size: 15px; }

/* Setup */
.setup-screen { text-align: center; padding: 40px 20px; }
.preset-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
  gap: 18px;
  margin: 32px 0 0;
}
.preset-card {
  display: flex;
  align-items: stretch;
  gap: 16px;
  padding: 22px;
  border: 1px solid var(--color-border);
  border-radius: 18px;
  background: linear-gradient(180deg, color-mix(in srgb, var(--color-primary-element) 6%, var(--color-main-background)), var(--color-main-background));
  text-align: left;
  box-shadow: 0 10px 30px rgba(15, 23, 42, 0.08);
}
.preset-icon {
  display: flex;
  align-items: flex-start;
  justify-content: center;
  min-width: 44px;
  font-size: 28px;
  line-height: 1;
}
.preset-content {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.preset-title {
  margin: 0;
  font-size: 20px;
  font-weight: 700;
  color: var(--color-main-text);
}
.preset-meta {
  margin: 0;
  color: var(--color-text-maxcontrast);
  font-size: 14px;
  line-height: 1.5;
}
.preset-note {
  margin: 0;
  font-size: 13px;
  line-height: 1.4;
}
.start-actions { display: flex; flex-direction: column; gap: 10px; align-items: center; margin-top: 24px; max-width: 300px; margin-left: auto; margin-right: auto; }

/* Timer */
.timer-display {
  font-size: 28px;
  line-height: 1.2;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  text-align: center;
  padding: 6px 20px;
  border-radius: 12px;
  transition: background 0.3s, color 0.3s;
  color: var(--color-main-text);
}
.timer-green { background: var(--color-success); color: var(--color-success-text, var(--color-success)); }
.timer-yellow { background: var(--color-warning); color: var(--color-warning-text, var(--color-warning)); }
.timer-red { background: var(--color-error); color: var(--color-error-text, var(--color-error)); }
.exam-status { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 4px 20px; margin-bottom: 8px; }
.exam-status__item { color: var(--color-text-maxcontrast); font-size: 13px; }
.exam-progress { margin-bottom: 12px; }
.resume-note { text-align: center; color: var(--color-primary-element); font-size: 13px; margin: -4px 0 12px; }
.lock-note { text-align: center; color: var(--color-warning-text, var(--color-warning)); font-size: 13px; margin: -4px 0 12px; font-weight: 600; }
.exam-mode-banner { margin: 0 0 12px; }
.hotkey-note {
  text-align: center;
  color: var(--color-text-maxcontrast);
  font-size: 12px;
  margin: -4px 0 12px;
}


/* Question Card */
.question-card {
  position: relative;
  background: var(--color-main-background);
  border: 1px solid var(--color-border);
  border-radius: 16px;
  padding: 60px 28px 28px;
  margin-bottom: 20px;
  box-shadow: 0 2px 8px rgba(0,0,0,0.04);
}

/* Snake Timer */
.snake-svg {
  position: absolute;
  top: 0;
  left: 0;
  pointer-events: none;
  z-index: 1;
  filter: drop-shadow(0 0 3px var(--color-success));
  transition: filter 0.5s ease;
}
.snake-svg.snake-warning {
  filter: drop-shadow(0 0 3px var(--color-warning));
}
.snake-svg.snake-danger {
  filter: drop-shadow(0 0 4px var(--color-error));
}
.snake-line {
  stroke: var(--color-element-success);
  transition: stroke-dashoffset 1s linear, stroke 0.5s ease;
}
.snake-warning .snake-line {
  stroke: var(--color-element-warning);
}
.snake-danger .snake-line {
  stroke: var(--color-element-error);
  animation: snakePulse 1.5s ease-in-out infinite;
}
@keyframes snakePulse {
  0%, 100% { opacity: 1; }
  50% { opacity: 0.4; }
}
.question-number { text-align: center; font-size: 13px; color: var(--color-text-maxcontrast); margin-bottom: 12px; font-weight: 500; }
.question-image { max-width: 100%; max-height: 200px; border-radius: 12px; border: 1px solid var(--color-border); margin-bottom: 16px; object-fit: contain; display: block; margin-left: auto; margin-right: auto; }
.question-text { font-size: 20px; font-weight: 500; line-height: 1.6; margin-bottom: 24px; text-align: center; color: var(--color-main-text); }

.answer-options { display: flex; flex-direction: column; gap: 10px; margin-bottom: 16px; }
.answer-btn {
  padding: 14px 20px;
  border: 2px solid var(--color-border);
  border-radius: 12px;
  background: var(--color-main-background);
  cursor: pointer;
  text-align: start;
  font-size: 15px;
  transition: all 0.15s;
  min-height: 52px;
  line-height: 1.5;
  color: var(--color-main-text);
}
.answer-btn:hover { border-color: var(--color-primary-element); background: var(--color-background-hover); }
.answer-btn.answer-selected {
  border-color: var(--color-primary-element);
  background: color-mix(in srgb, var(--color-primary-element) 12%, var(--color-main-background));
  color: var(--color-primary-element);
  font-weight: 600;
}
.multi-hint { text-align: center; font-size: 14px; font-weight: 600; color: var(--color-primary-element); margin-bottom: 16px; padding: 8px; background: color-mix(in srgb, var(--color-primary-element) 8%, transparent); border-radius: 8px; }
.confirm-btn { margin-top: 12px; }
.skip-btn { margin-top: 8px; }

/* Navigation Bar */
.nav-bar {
  position: fixed;
  bottom: 0;
  left: 0;
  width: 100%;
  background: var(--color-background-dark);
  box-shadow: 0 -2px 8px rgba(0,0,0,0.1);
  padding: 10px 16px;
  z-index: 5;
  display: flex;
  align-items: center;
  gap: 12px;
}
/* Only the question dots scroll; "End Exam" and "Abort" stay in view however many questions there
   are. "safe": centred overflow would put the first dots out of reach. The padding leaves room for
   the enlarged current dot and the focus ring. */
.nav-bar-inner {
  display: flex; gap: 6px; flex: 1; min-width: 0;
  justify-content: safe center; flex-wrap: nowrap;
  overflow-x: auto; -webkit-overflow-scrolling: touch;
  padding: 4px 6px;
}
.end-exam-btn { flex-shrink: 0; }
.abort-exam-btn { flex-shrink: 0; }
.nav-dot {
  width: 40px; height: 40px;
  border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
  font-size: 12px; font-weight: 600;
  cursor: pointer;
  flex-shrink: 0;
  transition: all 0.15s;
  background: var(--color-background-hover);
  color: var(--color-text-maxcontrast);
}
.nav-dot:hover { background: var(--color-border); }
.nav-dot-answered {
  background: color-mix(in srgb, var(--color-primary-element) 30%, transparent);
  color: var(--color-primary-element);
}
.nav-dot-current {
  background: var(--color-primary-element);
  color: var(--color-primary-element-text);
  transform: scale(1.15);
}

/* GitHub #76: .nav-dot:hover (grey) outranks .nav-dot-current; the current dot keeps its primary pair. */
.nav-dot-current:hover { background: var(--color-primary-element-hover); }

/* Exam screen needs bottom padding for nav bar */
.exam-screen { padding-bottom: 80px; scroll-margin-top: 12px; }
/* a long pool name wraps instead of ending in "…": it says where the button leads */
.next-exam-btn :deep(.button-vue__text) { white-space: normal; overflow-wrap: anywhere; }

/* Results */
.results-screen { padding: 32px 20px; }
.submit-error-screen { padding: 32px 20px; max-width: 600px; margin: 0 auto; }
.results-summary { display: flex; flex-direction: column; align-items: center; margin-bottom: 32px; }

.result-banner {
  width: 100%;
  max-width: 500px;
  margin-bottom: 24px;
  padding: 22px 24px;
  border-radius: 18px;
  text-align: center;
  border: 1px solid transparent;
  box-shadow: 0 10px 30px rgba(15, 23, 42, 0.08);
}
.result-banner--passed {
  background: color-mix(in srgb, var(--color-success) 14%, var(--color-main-background));
  border-color: color-mix(in srgb, var(--color-success) 35%, transparent);
}
.result-banner--neutral {
  background: color-mix(in srgb, var(--color-primary-element) 10%, var(--color-main-background));
  border-color: color-mix(in srgb, var(--color-primary-element) 30%, transparent);
}
.result-banner--failed {
  background: color-mix(in srgb, var(--color-error) 12%, var(--color-main-background));
  border-color: color-mix(in srgb, var(--color-error) 35%, transparent);
}
.result-banner__status {
  font-size: 22px;
  font-weight: 700;
  color: var(--color-main-text);
}
.result-banner__scaled-score {
  margin-top: 8px;
  font-size: 42px;
  font-weight: 800;
  color: var(--color-main-text);
}
.result-banner__pool {
  margin-bottom: 4px;
  font-weight: 600;
  overflow-wrap: anywhere;
}

.result-banner__required {
  margin-top: 10px;
  font-weight: 600;
}

.result-banner__threshold {
  margin-top: 8px;
  color: var(--color-text-maxcontrast);
  font-size: 14px;
}

.certification-result { width: 100%; max-width: 500px; margin-top: 12px; }
.certification-result__text,
.certification-result__retake { margin: 0 0 6px; }
.certification-result__retake { color: var(--color-text-maxcontrast); }
.certification-result__action { margin-top: 6px; }
.certificate-modal-body { padding: 24px; }
.end-exam-confirm { padding: 24px; }
.end-exam-confirm__actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 8px; margin-top: 16px; }

.stats-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; width: 100%; max-width: 500px; margin-top: 12px; }
.stat-item {
  text-align: center;
  padding: 12px 8px;
  background: var(--color-background-hover);
  border-radius: 10px;
  border: 1px solid var(--color-border);
}
.stat-value { font-size: 20px; font-weight: 700; color: var(--color-main-text); }
.stat-label { font-size: 12px; color: var(--color-text-maxcontrast); margin-top: 2px; }

/* Review */
.review-title { font-size: 18px; font-weight: 600; margin: 28px 0 16px; color: var(--color-main-text); }
.timeout-note { margin: 0 0 14px; text-align: center; color: var(--color-error-text, var(--color-error)); font-weight: 600; }
.review-list { border: 1px solid var(--color-border); border-radius: 12px; overflow: hidden; margin-bottom: 28px; }
.review-item { padding: 16px; border-bottom: 1px solid var(--color-border); }
.review-item:last-child { border-bottom: none; }
.review-correct { background: color-mix(in srgb, var(--color-success) 5%, var(--color-main-background)); }
.review-wrong { background: color-mix(in srgb, var(--color-error) 5%, var(--color-main-background)); }
.review-question { font-weight: 600; margin-bottom: 8px; color: var(--color-main-text); line-height: 1.5; overflow-wrap: anywhere; }
.review-answer { font-size: 14px; line-height: 1.5; margin-bottom: 4px; overflow-wrap: anywhere; }
.review-label { font-weight: 500; margin-inline-end: 8px; color: var(--color-text-maxcontrast); }
.text-success { color: var(--color-success-text, var(--color-success)); font-weight: 600; }
.text-error { color: var(--color-error-text, var(--color-error)); font-weight: 600; }

/* Multi-select review visualization */
.review-answers-detail { display: flex; flex-direction: column; gap: 6px; margin-top: 8px; }
.review-answer-item { display: flex; align-items: center; gap: 8px; padding: 8px 12px; border-radius: 8px; font-size: 14px; border: 1px solid var(--color-border); }
.ra-icon { font-weight: 700; flex-shrink: 0; width: 20px; text-align: center; }
.ra-correct-selected { border-color: var(--color-element-success); background: var(--color-success); color: var(--color-success-text, var(--color-success)); }
.ra-wrong-selected { border-color: var(--color-element-error); background: var(--color-error); color: var(--color-error-text, var(--color-error)); }
.ra-correct-missed { border-color: var(--color-element-warning); background: var(--color-warning); color: var(--color-warning-text, var(--color-warning)); }
.ra-neutral { color: var(--color-text-maxcontrast); }
.ra-selected { border-color: var(--color-primary-element); font-weight: 600; }
.review-verdict { font-weight: 600; margin: 4px 0; }

.open-answer-area { display: flex; flex-direction: column; gap: 12px; align-items: center; margin-bottom: 16px; }
.open-textarea { width: 100%; padding: 14px; font-size: 15px; border: 2px solid var(--color-border); border-radius: 12px; resize: vertical; min-height: 80px; box-sizing: border-box; }
.open-textarea:focus { border-color: var(--color-primary-element); outline: none; }
.open-answer-review { display: flex; flex-direction: column; gap: 8px; margin-top: 8px; margin-bottom: 12px; }
.open-review-row { padding: 10px 14px; border-radius: 8px; background: var(--color-background-hover); font-size: 14px; line-height: 1.5; }

.xp-earned { font-size: 22px; font-weight: 700; color: var(--color-primary-element); margin: 16px 0 8px; text-align: center; animation: xpFadeIn 0.5s ease-out 0.5s both; }
@keyframes xpFadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }

@media (max-width: 768px) {
  .timer-display { font-size: 24px; }
  .question-text { font-size: 17px; }
  .question-card { padding: 56px 20px 20px; }
  .stats-grid { grid-template-columns: repeat(2, 1fr); }
  .setup-screen { padding: 24px 12px; }
  .nav-bar { flex-wrap: wrap; gap: 6px 12px; padding: 6px 12px; }
  .nav-bar-inner { flex: 1 0 100%; }
  .end-exam-btn { flex: 1 1 auto; }
  .exam-screen { padding-bottom: 130px; }
  .preset-card {
    flex-direction: column;
    text-align: center;
  }
  .preset-icon {
    align-items: center;
  }
  .result-banner__scaled-score {
    font-size: 34px;
  }
}

@media (prefers-reduced-motion: reduce) {
  .snake-timer-svg { animation: none; }
  .xp-earned { animation: none; }
  .timer-danger .snake-timer-svg { animation: none; }
}
</style>
