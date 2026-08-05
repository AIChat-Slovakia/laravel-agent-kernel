// Lets .ts modules (e.g. Pages/Onboarding2/flow.ts) import .vue single-file
// components without editor "cannot find module" errors. Vite resolves these
// at build time regardless; this only informs the TypeScript language server.
declare module '*.vue' {
    import type { DefineComponent } from 'vue';

    const component: DefineComponent<Record<string, unknown>, Record<string, unknown>, unknown>;
    export default component;
}
