<template>
  <div class="question-list">
    <div class="question-list-header">
      <h3>{{ totalQuestions > 0 ? t('learning', 'Fragen ({n})', { n: totalQuestions }) : t('learning', 'Fragen') }}</h3>
      <div v-if="!readonly" class="header-actions">
        <NcButton v-if="aiAvailable" @click="showAIGenerator = true" variant="secondary">{{ t('learning', 'Mit KI generieren') }}</NcButton>
        <NcActions v-if="questions.length > 0">
          <NcActionButton @click="exportCsv" close-after-click>{{ t('learning', 'Export CSV') }}</NcActionButton>
          <NcActionButton @click="exportJson" close-after-click>{{ t('learning', 'Export JSON') }}</NcActionButton>
        </NcActions>
        <NcButton @click="showImportDialog = true" variant="secondary">{{ t('learning', 'Importieren') }}</NcButton>
        <NcButton @click="showCreateDialog" variant="primary">{{ t('learning', '+ Frage hinzufügen') }}</NcButton>
      </div>
    </div>

    <NcNoteCard v-if="exportNotice" type="warning" role="status" class="question-list__export-notice">
      {{ exportNotice }}
    </NcNoteCard>

    <div class="question-search-bar">
      <div class="question-search-wrapper">
        <input
          v-model="searchTerm"
          type="text"
          class="nc-input question-search-input"
          :placeholder="t('learning', 'Nach Text oder #Nummer suchen...')"
          @input="onSearch"
          @keydown.esc="clearSearch"
          @keydown.enter="jumpToFirstSearchResult"
        />
        <button v-if="searchTerm" type="button" class="clear-search-btn" :aria-label="t('learning', 'Suche leeren')" :title="t('learning', 'Suche leeren')" @click="clearSearch">
          <svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
      </div>
      <div v-if="searchResults.length > 0" class="question-search-results">
        <div v-for="r in searchResults" :key="r.id" class="question-search-hit" @click="jumpToSearchResult(r)" tabindex="0" role="button" @keydown.enter="jumpToSearchResult(r)">
          <span class="sr-id">#{{ r.id }}</span>
          <span class="sr-text">{{ searchHitText(r) }}</span>
          <span class="sr-pool">{{ r.pool_name }}</span>
        </div>
      </div>
      <div v-else-if="searchTerm.length >= 2 && !searchLoading && searchDone" class="question-search-empty">
        {{ t('learning', 'Keine Treffer') }}
      </div>
    </div>

    <NcNoteCard v-if="loadError" type="error">{{ loadError }}</NcNoteCard>

    <NcLoadingIcon v-if="loading" :size="44" class="loading-center" />

    <NcEmptyContent v-else-if="questions.length === 0 && !loadError"
      :name="t('learning', 'Noch keine Fragen')"
      :description="!readonly ? t('learning', 'Erstelle deine erste Frage oder importiere aus CSV/JSON') : t('learning', 'Dieser Pool hat noch keine Fragen')">
      <template v-if="!readonly" #action>
        <NcButton variant="primary" @click="showImportDialog = true">{{ t('learning', 'Fragen importieren') }}</NcButton>
      </template>
    </NcEmptyContent>

    <div v-else class="question-items">
      <div v-for="(question, index) in questions" :key="question.id" class="question-item" :class="{ 'question-item--focus': question.id === focusedId, 'question-item--still': question.id === focusedId && calm }" :data-question-id="question.id" tabindex="-1">
        <div class="question-header">
          <span class="question-number">Q{{ currentPage * pageSize + index + 1 }}</span>
          <span v-if="question.question_type === 'multi'" class="multi-badge">{{ t('learning', 'Multi') }}</span>
          <span v-if="question.question_type === 'open'" class="open-badge">{{ t('learning', 'Freitext') }}</span>
          <span v-if="question.difficulty" class="difficulty-badge" :class="question.difficulty">{{ t('learning', question.difficulty.charAt(0).toUpperCase() + question.difficulty.slice(1)) }}</span>
          <div v-if="!readonly" class="question-actions">
            <NcActions>
              <NcActionButton @click="openTranslationDialog(question)" close-after-click>{{ t('learning', 'Übersetzen') }}</NcActionButton>
              <NcActionButton @click="editQuestion(question)" close-after-click>{{ t('learning', 'Bearbeiten') }}</NcActionButton>
              <NcActionButton @click="deleteQuestion(question)" close-after-click>{{ t('learning', 'Löschen') }}</NcActionButton>
            </NcActions>
          </div>
        </div>
        <div v-if="question.exam_key || question.chapter_title || question.handbook_title" class="question-meta-row">
          <span v-if="question.exam_key" class="meta-badge exam">{{ question.exam_key }}</span>
          <span v-if="question.handbook_title" class="meta-badge handbook">{{ question.handbook_title }}</span>
          <span v-if="question.chapter_title" class="meta-badge chapter">
            {{ formatChapterLabel(question) }}
          </span>
        </div>
        <QuestionScenario :question="question" compact />
        <!-- Image display -->
        <img v-if="question.image_path" :src="questionImageUrl(question.id)" :alt="question.text" class="question-image" />
        <!-- a plain-text preview: question texts may carry Markdown, the list shows the words only -->
        <QuestionText tag="div" class="question-text" :text="question.text" />
        <template v-if="question.question_type === 'open'">
          <!-- a learner without access to the solutions gets the question without its model answer -->
          <div v-if="question.answers && question.answers.length > 0" class="model-answer-display">
            <span class="model-answer-label">{{ t('learning', 'Musterantwort') }}:</span>
            {{ question.answers[0].text }}
          </div>
        </template>
        <div v-else class="answers-list">
          <div v-for="answer in question.answers" :key="answer.id" class="answer-item" :class="{ correct: answer.is_correct }">
            <span class="answer-icon">{{ answer.is_correct ? '✓' : '○' }}</span>
            {{ answer.text }}
          </div>
        </div>
        <NcNoteCard v-if="question.explanation" type="info" class="explanation-card">
          <strong>{{ t('learning', 'Erklärung:') }}</strong> <QuestionText class="question-explanation" :text="question.explanation" />
        </NcNoteCard>
      </div>
    </div>

    <div v-if="totalQuestions > pageSize" class="pagination-bar">
      <NcButton variant="tertiary" :disabled="currentPage === 0" @click="prevPage">{{ t('learning', '\u2190 Zurück') }}</NcButton>
      <span class="pagination-info">{{ currentPage * pageSize + 1 }}–{{ Math.min((currentPage + 1) * pageSize, totalQuestions) }} / {{ totalQuestions }}</span>
      <NcButton variant="tertiary" :disabled="(currentPage + 1) * pageSize >= totalQuestions" @click="nextPage">{{ t('learning', 'Weiter \u2192') }}</NcButton>
    </div>

    <AccessibleDialog v-if="showDeleteConfirm" :name="t('learning', 'Frage löschen')" @closing="showDeleteConfirm = false; questionToDelete = null">
      <p>{{ t('learning', 'Möchtest du diese Frage wirklich löschen? Diese Aktion kann nicht rückgängig gemacht werden.') }}</p>
      <template #actions>
        <NcButton variant="tertiary" @click="showDeleteConfirm = false; questionToDelete = null">{{ t('learning', 'Abbrechen') }}</NcButton>
        <NcButton variant="error" @click="confirmDeleteQuestion">{{ t('learning', 'Löschen') }}</NcButton>
      </template>
    </AccessibleDialog>

    <QuestionForm v-if="showDialog" :question="editingQuestion" :busy="savingQuestion" @save="saveQuestion" @close="closeDialog" />
    <TranslationDialog v-if="showTranslationDialog" :question="translationQuestion" @close="closeTranslationDialog" @saved="closeTranslationDialog" />
    <ImportDialog v-if="showImportDialog" :poolId="poolId" @close="showImportDialog = false" @imported="onImported" />
    <AIGenerator v-if="showAIGenerator" :poolId="poolId" @close="showAIGenerator = false" @imported="onImported" />
  </div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton';
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard';
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent';
import NcActions from '@nextcloud/vue/components/NcActions';
import NcActionButton from '@nextcloud/vue/components/NcActionButton';
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon';
import axios from '@nextcloud/axios';
import { generateUrl } from '@nextcloud/router';
import { showSuccess, showError } from '@nextcloud/dialogs';
import QuestionForm from './QuestionForm.vue';
import QuestionText from './QuestionText.vue';
import QuestionScenario from './QuestionScenario.vue';
import TranslationDialog from './TranslationDialog.vue';
import ImportDialog from './ImportDialog.vue';
import AIGenerator from './AIGenerator.vue';
import AccessibleDialog from './AccessibleDialog.vue';
import { useOptionalA11yStore } from '../stores/a11yStore.js';
import { stripMarkdown } from '../utils/plainMarkdown.js';

export default {
  name: 'QuestionList',
  components: { QuestionText, QuestionScenario, AccessibleDialog, NcButton, NcNoteCard, NcEmptyContent, NcActions, NcActionButton, NcLoadingIcon, QuestionForm, TranslationDialog, ImportDialog, AIGenerator },
  props: {
    poolId: { type: Number, required: true },
    poolName: { type: String, required: true },
    readonly: { type: Boolean, default: false },
    // GitHub #98: a question picked in the pool search; the list opens its page, scrolls to it,
    // marks it briefly and, where the pool may be edited, opens the editor. Then 'focus-done'.
    focusQuestionId: { type: Number, default: null }
  },
  emits: ['back', 'focus-done'],
  data() {
    return { questions: [], loading: false, loadError: null, showDialog: false, showTranslationDialog: false, translationQuestion: null, showImportDialog: false, showAIGenerator: false, aiAvailable: false, editingQuestion: null, currentPage: 0, pageSize: 50, totalQuestions: 0, showDeleteConfirm: false, questionToDelete: null, searchTerm: '', searchResults: [], searchLoading: false, searchDone: false, searchTimer: null, savingQuestion: false, focusedId: null, focusTimer: null, exporting: false, exportNotice: '', a11y: useOptionalA11yStore() };
  },
  computed: {
    // the app's own "Ruhige Darstellung" (personal settings), beside the system's reduced motion
    calm() { return this.a11y?.animationsEnabled === false; },
  },
  watch: {
    async poolId() { this.currentPage = 0; this.exportNotice = ''; await this.loadQuestions(); this.applyFocus(); },
    focusQuestionId(id) { if (id && !this.loading) this.applyFocus(); },
  },
  async mounted() { this.checkAIAvailable(); await this.loadQuestions(); this.applyFocus(); },
  beforeUnmount() { clearTimeout(this.focusTimer); },
  methods: {
    searchHitText(hit) {
      const text = stripMarkdown(hit.text);
      return text.length > 100 ? text.substring(0, 100) + '...' : text;
    },
    formatChapterLabel(question) {
      if (!question.chapter_title) {
        return ''
      }
      return question.chapter_order
        ? t('learning', 'Chapter {n}: {title}', { n: question.chapter_order, title: question.chapter_title })
        : question.chapter_title
    },
    async checkAIAvailable() {
      if (this.readonly) return;
      try {
        const r = await axios.get(generateUrl('/apps/learning/api/ai/available'));
        this.aiAvailable = r.data.available === true;
      } catch (e) { /* optional */ }
    },
    questionImageUrl(questionId) {
      return generateUrl('/apps/learning/api/questions/' + questionId + '/image');
    },
    async loadQuestions() {
      this.loading = true; this.loadError = null;
      try {
        const offset = this.currentPage * this.pageSize;
        const response = await axios.get(generateUrl('/apps/learning/api/pools/' + this.poolId + '/questions'), { params: { limit: this.pageSize, offset } });
        const data = response.data;
        if (data && Array.isArray(data.questions)) {
          this.questions = data.questions;
          this.totalQuestions = data.total || data.questions.length;
        } else {
          this.questions = Array.isArray(data) ? data : [];
          this.totalQuestions = this.questions.length;
        }
      } catch (error) {
        this.loadError = t('learning', 'Fragen konnten nicht geladen werden. Prüfe deine Verbindung und versuche es erneut.');
      } finally { this.loading = false; }
    },
    prevPage() { if (this.currentPage > 0) { this.currentPage--; this.loadQuestions(); } },
    nextPage() { if ((this.currentPage + 1) * this.pageSize < this.totalQuestions) { this.currentPage++; this.loadQuestions(); } },
    onSearch() {
      this.searchDone = false;
      clearTimeout(this.searchTimer);
      if (this.searchTerm.length < 2) { this.searchResults = []; return; }
      this.searchTimer = setTimeout(() => this.doSearch(), 300);
    },
    async doSearch() {
      this.searchLoading = true;
      try {
        // Searched in this pool on the server: a search over all pools returned 50 hits and the
        // ones of this pool could be cut off before the filter here (audit #108).
        const response = await axios.get(generateUrl('/apps/learning/api/questions/search'), { params: { query: this.searchTerm, poolId: this.poolId } });
        this.searchResults = (Array.isArray(response.data) ? response.data : []).filter(q => q.pool_id === this.poolId);
      } catch { this.searchResults = []; }
      this.searchLoading = false;
      this.searchDone = true;
    },
    async jumpToSearchResult(result) {
      this.clearSearch();
      // Another page: the server gave the hit's place in the pool's order, so open its page.
      // This used to reload page 1, where the question was not (audit #108).
      if (!this.questions.some(q => q.id === result.id) && Number.isInteger(result.position)) {
        this.currentPage = Math.floor(result.position / this.pageSize);
        await this.loadQuestions();
      }
      await this.$nextTick();
      const el = this.$el.querySelector('.question-item[data-question-id="' + result.id + '"]');
      if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    },
    /** GitHub #98: open the question the pool search picked (see the focusQuestionId prop). */
    async applyFocus() {
      const id = this.focusQuestionId;
      if (!id) return;
      let question = this.questions.find(q => q.id === id);
      if (!question) {
        // Not on this page: the in-pool search by ID gives its place in the pool's order.
        try {
          const response = await axios.get(generateUrl('/apps/learning/api/questions/search'), { params: { query: String(id), poolId: this.poolId } });
          const hit = (Array.isArray(response.data) ? response.data : []).find(q => q.id === id);
          if (hit && Number.isInteger(hit.position)) {
            this.currentPage = Math.floor(hit.position / this.pageSize);
            await this.loadQuestions();
          }
        } catch { /* the list stays on its page */ }
        question = this.questions.find(q => q.id === id);
      }
      this.$emit('focus-done');
      if (!question) return;
      await this.$nextTick();
      const el = this.$el.querySelector('.question-item[data-question-id="' + id + '"]');
      if (el) {
        // the system's reduced motion and the app's own "Ruhige Darstellung" alike
        const reduce = this.calm || (typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
        el.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' });
        // The keyboard and the screen reader land on the question, not at the top of the list.
        el.focus({ preventScroll: true });
      }
      this.focusedId = id;
      clearTimeout(this.focusTimer);
      this.focusTimer = setTimeout(() => { this.focusedId = null; }, 2500);
      if (!this.readonly) {
        this.editQuestion(question);
      }
    },
    jumpToFirstSearchResult() {
      if (this.searchResults.length > 0) this.jumpToSearchResult(this.searchResults[0]);
    },
    clearSearch() { this.searchTerm = ''; this.searchResults = []; this.searchDone = false; },
    showCreateDialog() { this.editingQuestion = null; this.showDialog = true; },
    openTranslationDialog(question) { this.translationQuestion = question; this.showTranslationDialog = true; },
    closeTranslationDialog() { this.showTranslationDialog = false; this.translationQuestion = null; },
    editQuestion(question) { this.editingQuestion = question; this.showDialog = true; },
    closeDialog() { this.showDialog = false; this.editingQuestion = null; },
    onImported() { this.showImportDialog = false; this.loadQuestions(); },
    async saveQuestion(questionData) {
      // One save at a time: a second click while the POST runs would create the question twice.
      if (this.savingQuestion) return;
      this.savingQuestion = true;
      try {
        const { imageFile, removeImage, questionType, ...data } = questionData;
        data.questionType = questionType || 'single';
        let questionId;

        if (this.editingQuestion) {
          await axios.put(generateUrl('/apps/learning/api/questions/' + this.editingQuestion.id), data);
          questionId = this.editingQuestion.id;
          showSuccess(t('learning', 'Frage aktualisiert'));
        } else {
          const response = await axios.post(generateUrl('/apps/learning/api/questions'), { ...data, poolId: this.poolId });
          questionId = response.data.id;
          showSuccess(t('learning', 'Frage erstellt'));
        }

        // Handle image upload/removal after question save
        if (imageFile && questionId) {
          const formData = new FormData();
          formData.append('image', imageFile);
          await axios.post(generateUrl('/apps/learning/api/questions/' + questionId + '/image'), formData, {
            headers: { 'Content-Type': 'multipart/form-data' }
          });
        } else if (removeImage && questionId) {
          await axios.delete(generateUrl('/apps/learning/api/questions/' + questionId + '/image'));
        }

        this.closeDialog(); this.loadQuestions();
      } catch (error) {
        showError(error.response?.data?.error || t('learning', 'Frage konnte nicht gespeichert werden'));
      } finally {
        this.savingQuestion = false;
      }
    },
    exportCsv() {
      window.location.href = generateUrl('/apps/learning/api/pools/' + this.poolId + '/export/csv');
    },
    /**
     * Fetched, not opened: the file's _meta says how many images and audio tracks it leaves out
     * (DataMobilityService::exportPoolDocument), and the page has to say so.
     */
    async exportJson() {
      if (this.exporting) return;
      const { poolId, poolName } = this;
      this.exporting = true;
      this.exportNotice = '';
      try {
        // 'text': the file is saved exactly as the server wrote it
        const { data } = await axios.get(generateUrl('/apps/learning/api/pools/' + poolId + '/export/json'), { responseType: 'text' });
        const url = URL.createObjectURL(new Blob([data], { type: 'application/json' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = 'pool-' + poolId + '.json';
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 0);
        if (poolId === this.poolId) this.exportNotice = this.omittedMediaNotice(data);
      } catch (error) {
        showError(error.response?.status === 429
          ? t('learning', 'Gerade wurde zu oft exportiert. Bitte versuche es in einer Minute noch einmal.')
          : t('learning', 'Export fehlgeschlagen für {title}', { title: poolName }, undefined, { escape: false, sanitize: false }));
      } finally {
        this.exporting = false;
      }
    },
    omittedMediaNotice(json) {
      let meta;
      try { meta = JSON.parse(json)._meta; } catch { return ''; }
      const images = Number(meta?.omitted_images) || 0;
      const audio = Number(meta?.omitted_audio) || 0;
      if (images === 0 && audio === 0) return '';
      const parts = [t('learning', 'Die exportierte Datei enthält keine Bilder und Tonspuren. Es fehlen: Bilder: {images} · Tonspuren: {audio}.', { images, audio })];
      if (images > 0) parts.push(t('learning', 'Sichere die Bilder getrennt und füge sie nach einem Import von Hand wieder hinzu.'));
      if (audio > 0) parts.push(t('learning', 'Tonspuren kann nur die Administration als Medienpaket übertragen.'));
      return parts.join(' ');
    },
    deleteQuestion(question) {
      this.questionToDelete = question;
      this.showDeleteConfirm = true;
    },
    async confirmDeleteQuestion() {
      if (!this.questionToDelete) return;
      try {
        await axios.delete(generateUrl('/apps/learning/api/questions/' + this.questionToDelete.id));
        showSuccess(t('learning', 'Frage gelöscht'));
        this.showDeleteConfirm = false;
        this.questionToDelete = null;
        this.loadQuestions();
      } catch (error) { showError(error.response?.data?.error || t('learning', 'Frage konnte nicht gelöscht werden')); }
    }
  }
};
</script>

<style scoped>
/* #66: explanations are authored with paragraphs (\n); keep them. */
.question-explanation { white-space: pre-line; }
.question-list-header { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; margin-bottom: 24px; gap: 16px; }
.question-list-header h3 { flex: 1 1 12em; min-width: 0; margin: 0; font-size: 20px; color: var(--color-main-text); overflow-wrap: anywhere; }
/* The toolbar wraps instead of squeezing: each button keeps its full label ("Mit KI generieren",
   "+ Frage hinzufügen"), and a label wider than the whole row breaks into two lines, never "Mit K…". */
.header-actions { display: flex; flex-wrap: wrap; gap: 10px; min-width: 0; max-width: 100%; }
.header-actions > * { flex-shrink: 0; max-width: 100%; }
.question-list .header-actions :deep(.button-vue__text) { white-space: normal; overflow-wrap: anywhere; text-overflow: clip; text-align: center; }
.question-search-bar { margin-bottom: 16px; position: relative; max-width: 500px; }
.question-search-wrapper { position: relative; display: flex; align-items: center; }
.question-search-input { width: 100%; padding-block: 8px; padding-inline: 12px 32px; border-radius: 8px; font-size: 14px; }
.question-search-bar .clear-search-btn { position: absolute; inset-inline-end: 8px; background: none; border: none; cursor: pointer; color: var(--color-text-maxcontrast); padding: 4px; }
#app-learning .question-search-bar .clear-search-btn { min-width: 24px; min-height: 24px; display: inline-flex; align-items: center; justify-content: center; }
.question-search-results { list-style: none; margin: 4px 0 0; padding: 0; background: var(--color-main-background); border: 1px solid var(--color-border); border-radius: 8px; max-height: 280px; overflow-y: auto; box-shadow: 0 4px 12px rgba(0,0,0,0.1); position: absolute; z-index: 10; width: 100%; }
.question-search-results .question-search-hit { display: flex; align-items: center; gap: 8px; padding: 8px 12px; cursor: pointer; border-bottom: 1px solid var(--color-border-dark); }
.question-search-results .question-search-hit:last-child { border-bottom: none; }
.question-search-results .question-search-hit:hover { background: var(--color-background-hover); }
.question-search-results .sr-id { font-family: monospace; font-size: 12px; color: var(--color-text-maxcontrast); flex-shrink: 0; }
.question-search-results .sr-text { min-width: 0; font-size: 13px; color: var(--color-main-text); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; flex: 1; }
.question-search-results .sr-pool { display: none; }
.question-search-empty { text-align: center; padding: 12px; color: var(--color-text-maxcontrast); font-size: 13px; }
.question-items { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(480px, 100%), 1fr)); gap: 16px; }
.question-item { min-width: 0; overflow-wrap: anywhere; border: 1px solid var(--color-border); border-radius: 12px; padding: 20px 24px; background: var(--color-main-background); transition: transform 0.2s, box-shadow 0.2s; }
.question-item:hover { transform: translateY(-2px); box-shadow: 0 4px 12px color-mix(in srgb, var(--color-main-text) 8%, transparent); }
.question-header { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 12px; }
.question-meta-row { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 12px; }
.question-number { font-weight: 700; color: var(--color-primary-element); font-size: 13px; background: var(--color-primary-element-light); padding: 2px 8px; border-radius: 4px; }
.multi-badge { padding: 2px 10px; border-radius: 6px; font-size: 11px; font-weight: 600; text-transform: uppercase; background: color-mix(in srgb, var(--color-primary-element) 15%, transparent); color: var(--color-primary-element); border: 1px solid var(--color-primary-element); }
.open-badge { padding: 2px 10px; border-radius: 6px; font-size: 11px; font-weight: 600; text-transform: uppercase; background: color-mix(in srgb, var(--color-warning) 15%, transparent); color: var(--color-warning-text); border: 1px solid var(--color-warning); }
.meta-badge { max-width: 100%; min-width: 0; overflow-wrap: anywhere; padding: 3px 10px; border-radius: 999px; font-size: 11px; font-weight: 600; }
.meta-badge.exam { background: color-mix(in srgb, var(--color-primary-element) 14%, transparent); color: var(--color-primary-element); }
.meta-badge.handbook { background: color-mix(in srgb, var(--color-success) 10%, transparent); color: var(--color-success-text); }
.meta-badge.chapter { background: color-mix(in srgb, var(--color-warning) 14%, transparent); color: var(--color-warning-text); }
.model-answer-display { padding: 10px 14px; border-radius: 8px; background: color-mix(in srgb, var(--color-warning) 8%, var(--color-main-background)); font-size: 13px; line-height: 1.5; margin-bottom: 12px; border: 1px solid color-mix(in srgb, var(--color-warning) 25%, transparent); color: var(--color-main-text); }
.model-answer-label { font-weight: 600; color: var(--color-warning-text); }
.difficulty-badge { padding: 2px 10px; border-radius: 6px; font-size: 11px; font-weight: 600; text-transform: uppercase; }
.difficulty-badge.easy { background: color-mix(in srgb, var(--color-success) 15%, transparent); color: var(--color-success-text); border: 1px solid var(--color-success); }
.difficulty-badge.medium { background: color-mix(in srgb, var(--color-warning) 15%, transparent); color: var(--color-warning-text); border: 1px solid var(--color-warning); }
.difficulty-badge.hard { background: color-mix(in srgb, var(--color-error) 15%, transparent); color: var(--color-error-text); border: 1px solid var(--color-error); }
.question-actions { margin-left: auto; }
.question-image { max-width: 100%; max-height: 200px; border-radius: var(--border-radius-large); border: 1px solid var(--color-border); margin-bottom: 12px; object-fit: contain; }
.question-text { overflow-wrap: anywhere; font-size: 15px; line-height: 1.6; margin-bottom: 14px; font-weight: 500; color: var(--color-main-text); }
.answers-list { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(200px, 100%), 1fr)); gap: 8px; margin-bottom: 12px; }
.answer-item { min-width: 0; overflow-wrap: anywhere; padding: 10px 14px; border-radius: 8px; background: var(--color-background-hover); font-size: 13px; display: flex; align-items: center; gap: 10px; line-height: 1.4; color: var(--color-text-maxcontrast); border: 1px solid transparent; transition: transform 0.15s; }
.answer-item.correct { background: color-mix(in srgb, var(--color-success) 10%, var(--color-main-background)); color: var(--color-success-text, var(--color-success)); font-weight: 600; border-color: var(--color-border-success, var(--color-element-success)); }
.answer-icon { width: 22px; height: 22px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 700; flex-shrink: 0; line-height: 1; }
.correct .answer-icon { background: var(--color-success); color: var(--color-success-text, var(--color-success)); }
.answer-item:not(.correct) .answer-icon { background: var(--color-background-dark); color: var(--color-text-maxcontrast); font-size: 10px; }
.explanation-card { margin-top: 8px; }
.loading-center { display: block; margin: 60px auto; }
.pagination-bar { display: flex; justify-content: center; align-items: center; gap: 16px; margin-top: 24px; padding: 12px 0; }
.pagination-info { font-size: 14px; color: var(--color-text-maxcontrast); font-weight: 500; }
@media (max-width: 1024px) {
  /* iOS zooms the page into a text field whose font is under 16 px */
  .question-search-input { font-size: 16px; }
  /* phone-sized tap targets for the toolbar */
  /* one class more than NcButton's own .button-vue[data-v] rule, so the order of the CSS files does not decide */
  .question-list .header-actions :deep(.button-vue) { --button-size: 44px; }
}
@media (max-width: 768px) {
  .question-list-header { flex-direction: column; align-items: stretch; }
  /* in a column the 12em basis became a height: a long pool name left an empty band under it */
  .question-list-header h3 { flex: none; }
  .header-actions { justify-content: flex-end; }
  .question-items { grid-template-columns: minmax(0, 1fr); }
  .answers-list { grid-template-columns: minmax(0, 1fr); }
  .question-item { padding: 14px 16px; }
}

/* GitHub #98: the question the pool search opened is marked for a moment. */
.question-item--focus { outline: 2px solid var(--color-primary-element); outline-offset: 2px; animation: question-focus-pulse 1.2s ease-out 2; }
/* "Ruhige Darstellung" (a11yStore): marked by the outline only, no pulse */
.question-item--focus.question-item--still { animation: none; }
.question-item:focus { outline: 2px solid var(--color-primary-element); outline-offset: 2px; }
.question-item:focus:not(:focus-visible):not(.question-item--focus) { outline: none; }
@keyframes question-focus-pulse {
  0% { box-shadow: 0 0 0 0 color-mix(in srgb, var(--color-primary-element) 45%, transparent); }
  100% { box-shadow: 0 0 0 12px color-mix(in srgb, var(--color-primary-element) 0%, transparent); }
}

@media (prefers-reduced-motion: reduce) {
  .question-item:hover { transform: none; }
  .question-item--focus { animation: none; }
}
</style>
