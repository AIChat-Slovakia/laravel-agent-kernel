import axios from 'axios';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

// Mutating actions (model switch, employee provisioning, etc.) can block on
// queued backend work - give them a 60s ceiling so they don't get killed by
// the default browser/network timeout while the agent reconnects.
window.axios.defaults.timeout = 60_000;
