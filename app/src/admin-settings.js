import { createApp } from 'vue';
import { translate as t, translatePlural as n } from '@nextcloud/l10n';
import AdminSettings from './components/AdminSettings.vue';
// Phone: text fields >= 16 px (no iOS zoom), NcSelect buttons >= 24 px
import './styles/mobile-inputs.css';

const app = createApp(AdminSettings);

app.config.globalProperties.t = t;
app.config.globalProperties.n = n;
app.mount('#learning-admin-settings');
