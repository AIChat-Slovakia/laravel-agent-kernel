import '../css/app.css';
import '../css/dashboard.css';
import './bootstrap';

import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, h, Transition } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';

const appName = import.meta.env.VITE_APP_NAME || 'Agent Kernel';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob('./Pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        return createApp({
            render() {
                // The page tree is keyed by url and wrapped in an out-in
                // transition, so it fades on every navigation.
                return h(App, { ...props }, {
                    default: ({ Component, page }) => h(Transition, {
                        name: 'page',
                        mode: 'out-in',
                        appear: true,
                    }, () => h(Component, { key: page.url })),
                });
            },
        })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#1a1a1a',
    },
});
