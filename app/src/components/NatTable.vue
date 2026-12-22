<template>
  <section class="sim-tool" :class="{ 'sim-tool--embedded': isEmbedded }">
    <header v-if="!isEmbedded" class="sim-tool__header">
      <div>
        <p class="sim-tool__eyebrow">{{ t('learning', 'Network fundamentals') }}</p>
        <h2 class="sim-tool__title">{{ t('learning', 'NAT-Tabelle') }}</h2>
        <p class="sim-tool__subtitle">{{ t('learning', 'Vergleiche Static NAT, Dynamic NAT und PAT direkt an einem übersetzten Paketfluss.') }}</p>
      </div>
    </header>

    <nav v-if="!isEmbedded" class="sim-tool__tabs" role="tablist" @keydown="moveTablistFocus">
      <button type="button" class="sim-tool__tab" :class="{ 'sim-tool__tab--active': currentView === 'simulator' }" role="tab" :aria-selected="currentView === 'simulator' ? 'true' : 'false'" @click="view = 'simulator'">{{ t('learning', 'Simulator') }}</button>
      <button type="button" class="sim-tool__tab" :class="{ 'sim-tool__tab--active': currentView === 'exercise' }" role="tab" :aria-selected="currentView === 'exercise' ? 'true' : 'false'" @click="view = 'exercise'">{{ t('learning', 'Übung') }}</button>
      <button type="button" class="sim-tool__tab" :class="{ 'sim-tool__tab--active': currentView === 'practicum' }" role="tab" :aria-selected="currentView === 'practicum' ? 'true' : 'false'" @click="view = 'practicum'">{{ t('learning', 'Praxis') }}</button>
    </nav>

    <section v-if="currentView === 'simulator'" class="sim-tool__panel">
      <div class="sim-tool__grid">
        <label class="sim-tool__field">
          <span>{{ t('learning', 'NAT-Typ') }}</span>
          <select v-model="natType" class="sim-tool__input">
            <option value="static">Static NAT</option>
            <option value="dynamic">Dynamic NAT</option>
            <option value="pat">PAT / Overload</option>
          </select>
        </label>
        <label class="sim-tool__field">
          <span>{{ t('learning', 'Inside Source') }}</span>
          <input v-model.trim="packet.sourceIp" class="sim-tool__input" type="text" :aria-invalid="errors.sourceIp ? 'true' : null">
          <small v-if="errors.sourceIp" class="sim-tool__field-error" role="alert">{{ errors.sourceIp }}</small>
        </label>
        <label class="sim-tool__field">
          <span>{{ t('learning', 'Source Port') }}</span>
          <input v-model.number="packet.sourcePort" class="sim-tool__input" type="number" min="1" max="65535" :aria-invalid="errors.sourcePort ? 'true' : null">
          <small v-if="errors.sourcePort" class="sim-tool__field-error" role="alert">{{ errors.sourcePort }}</small>
        </label>
        <label class="sim-tool__field">
          <span>{{ t('learning', 'Outside Destination') }}</span>
          <input v-model.trim="packet.destinationIp" class="sim-tool__input" type="text" :aria-invalid="errors.destinationIp ? 'true' : null">
          <small v-if="errors.destinationIp" class="sim-tool__field-error" role="alert">{{ errors.destinationIp }}</small>
        </label>
        <label class="sim-tool__field">
          <span>{{ t('learning', 'Destination Port') }}</span>
          <input v-model.number="packet.destinationPort" class="sim-tool__input" type="number" min="1" max="65535" :aria-invalid="errors.destinationPort ? 'true' : null">
          <small v-if="errors.destinationPort" class="sim-tool__field-error" role="alert">{{ errors.destinationPort }}</small>
        </label>
      </div>

      <button class="sim-tool__btn" type="button" @click="simulateCurrent">{{ t('learning', 'Übersetzen') }}</button>

      <div v-if="translation" class="sim-tool__flow">
        <article class="sim-tool__stage">
          <span>{{ t('learning', 'Inside') }}</span>
          <strong>{{ visualization.inside }}</strong>
        </article>
        <article class="sim-tool__stage sim-tool__stage--device">
          <span>NAT Device</span>
          <strong>{{ visualization.device }}</strong>
        </article>
        <article class="sim-tool__stage">
          <span>{{ t('learning', 'Outside') }}</span>
          <strong>{{ visualization.outside }}</strong>
        </article>
      </div>

      <NcNoteCard v-if="translation" :type="translation.status === 'translated' ? 'success' : 'error'">
        {{ translation.status === 'translated'
          ? t('learning', 'Die NAT-Übersetzung wurde erfolgreich aufgebaut.')
          : t('learning', 'Keine Übersetzung möglich: Pool oder Mapping prüfen.') }}
      </NcNoteCard>

      <div v-if="translation && translation.table.length" class="sim-tool__table-wrap">
        <table class="sim-tool__table">
          <thead>
            <tr>
              <th>{{ t('learning', 'Inside Local') }}</th>
              <th>{{ t('learning', 'Inside Global') }}</th>
              <th>{{ t('learning', 'Outside Local') }}</th>
              <th>{{ t('learning', 'Outside Global') }}</th>
              <th>{{ t('learning', 'Protocol') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(entry, index) in translation.table" :key="`nat-entry-${index}`">
              <td>{{ entry.insideLocal }}<template v-if="entry.insidePort">:{{ entry.insidePort }}</template></td>
              <td>{{ entry.insideGlobal }}<template v-if="entry.insideGlobalPort">:{{ entry.insideGlobalPort }}</template></td>
              <td>{{ entry.outsideLocal }}</td>
              <td>{{ entry.outsideGlobal }}</td>
              <td>{{ entry.protocol }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-else-if="currentView === 'exercise'" class="sim-tool__panel">
      <div v-if="!isEmbedded" class="sim-tool__scenario-grid">
        <button v-for="entry in scenarios" :key="entry.id" class="sim-tool__scenario" :class="{ 'sim-tool__scenario--active': activeScenario && activeScenario.id === entry.id }" @click="loadScenario(entry)">
          <strong>{{ entry.title }}</strong>
          <span>{{ entry.question }}</span>
        </button>
      </div>

      <NcEmptyContent
        v-if="!activeScenario"
        :name="t('learning', 'Noch keine NAT-Übung')"
        :description="t('learning', 'Wähle ein NAT-Szenario aus.')"
      />

      <div v-else class="sim-tool__exercise">
        <h3>{{ activeScenario.title }}</h3>
        <p>{{ activeScenario.question }}</p>
        <div v-if="hairpinDestination" class="sim-tool__hint sim-tool__status sim-tool__status--info">
          Hairpin -> {{ hairpinDestination }}
        </div>
        <div class="sim-tool__options">
          <button v-for="option in activeScenario.options" :key="option.id" class="sim-tool__option" @click="answerScenario(option.id)">
            {{ option.label }}
          </button>
        </div>
        <NcNoteCard v-if="feedback" :type="feedback.correct ? 'success' : 'error'">
          {{ feedback.message }}
        </NcNoteCard>
      </div>
    </section>

    <section v-else-if="currentView === 'practicum'" class="sim-tool__panel">
      <PracticumRunner simulator-type="nat" />
    </section>
  </section>
</template>

<script>
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import PracticumRunner from './PracticumRunner.vue'
import natScenarios from '../../data/nat_scenarios.json'
import { buildNatVisualization, findHairpinTranslation, simulateNat } from '../utils/natEngine.js'
import { isIpv4, isPort } from '../utils/subnetMath.js'
import { moveTablistFocus } from '../utils/tablistKeydown.js'

export default {
  name: 'NatTable',
  components: {
    NcEmptyContent,
    NcNoteCard,
    PracticumRunner,
  },
  props: {
    mode: {
      type: String,
      default: 'standalone',
    },
    scenario: {
      type: Object,
      default: null,
    },
  },
  emits: ['result'],
  data() {
    return {
      view: this.mode === 'embedded' ? 'exercise' : 'simulator',
      natType: 'pat',
      packet: {
        sourceIp: '10.0.0.20',
        sourcePort: 53000,
        destinationIp: '198.51.100.50',
        destinationPort: 443,
        protocol: 'tcp',
      },
      errors: {},
      translation: null,
      visualization: null,
      scenarios: natScenarios,
      activeScenario: null,
      feedback: null,
    }
  },
  computed: {
    isEmbedded() {
      return this.mode === 'embedded'
    },
    currentView() {
      return this.isEmbedded ? 'exercise' : this.view
    },
    hairpinDestination() {
      if (!this.activeScenario) {
        return null
      }
      const hairpin = findHairpinTranslation(this.activeScenario.packet, this.activeScenario.config.mappings || [])
      return hairpin ? hairpin.destinationIp : null
    },
  },
  created() {
    if (this.scenario) {
      this.loadScenario(this.scenario)
    }
  },
  beforeUnmount() {
    // Keine aktiven Timer oder globalen Event-Listener registriert.
    // Hook vorhanden für sauberes Embedded-Rendering in SimulatorShell.
  },
  methods: {
    moveTablistFocus,
    /** One message per field that holds no usable address or port. */
    packetErrors() {
      const errors = {}
      for (const field of ['sourceIp', 'destinationIp']) {
        if (!isIpv4(this.packet[field])) errors[field] = t('learning', 'Bitte eine gültige IPv4-Adresse eingeben, z. B. 192.168.1.10.')
      }
      for (const field of ['sourcePort', 'destinationPort']) {
        if (!isPort(this.packet[field])) errors[field] = t('learning', 'Bitte einen Port von 1 bis 65535 eingeben.')
      }
      return errors
    },
    simulateCurrent() {
      this.errors = this.packetErrors()
      if (Object.keys(this.errors).length) {
        this.translation = null
        this.visualization = null
        return
      }
      const config = this.natType === 'static'
        ? {
          type: 'static',
          mappings: [{ insideLocal: this.packet.sourceIp, insideGlobal: '203.0.113.10' }],
        }
        : this.natType === 'dynamic'
          ? {
            type: 'dynamic',
            pool: ['203.0.113.10', '203.0.113.11'],
          }
          : {
            type: 'pat',
            publicIp: '203.0.113.10',
          }
      this.translation = simulateNat(this.packet, config)
      this.visualization = buildNatVisualization(this.packet, this.translation)
      this.$emit('result', this.translation)
    },
    loadScenario(entry) {
      this.activeScenario = entry
      this.feedback = null
    },
    answerScenario(optionId) {
      const correct = optionId === this.activeScenario.answer
      this.feedback = {
        correct,
        message: correct
          ? t('learning', 'Richtig. Die NAT-Übersetzung passt genau zu diesem Typ oder Symptom.')
          : t('learning', 'Noch nicht. Prüfe Mapping, Poolgröße oder Port-Übersetzung erneut.'),
      }
      this.$emit('result', {
        scenarioId: this.activeScenario.id,
        correct,
      })
    },
  },
}
</script>

<style scoped>
.sim-tool__flow {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 0.75rem;
}
.sim-tool__stage {
  display: grid;
  gap: 0.35rem;
  padding: 1rem;
  border: 1px solid var(--sim-border);
  border-radius: 16px;
  background: var(--sim-panel-elevated);
  color: var(--sim-text);
}
.sim-tool__stage--device {
  background: linear-gradient(135deg, rgba(88, 166, 255, 0.12), rgba(0, 230, 118, 0.08));
  box-shadow: var(--sim-glow-accent);
}
.sim-tool__field-error {
  display: block;
  margin-top: 4px;
  /* lighter than --sim-danger, which has 3.6:1 on a hovered table row */
  color: #ff7b72;
  font-size: 0.75rem;
  line-height: 1.4;
}
.sim-tool__hint {
  padding: 0.75rem 1rem;
}

@media (max-width: 768px) {
  .sim-tool__flow {
    grid-template-columns: 1fr;
  }
}
</style>
