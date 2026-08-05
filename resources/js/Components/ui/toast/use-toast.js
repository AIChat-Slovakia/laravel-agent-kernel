import { reactive } from 'vue'

// Module-level singleton store so any component can raise a toast and the single
// <Toaster /> (mounted in the app shell) renders it.
const state = reactive({ toasts: [] })
let seq = 0

export function useToast() {
    function toast({ title = '', description = '', variant = 'default', duration = 4000, action = null } = {}) {
        const id = ++seq
        state.toasts.push({ id, title, description, variant, duration, action, open: true })
        return {
            id,
            dismiss: () => dismiss(id),
        }
    }

    function dismiss(id) {
        const t = state.toasts.find((x) => x.id === id)
        if (t) t.open = false
        // Remove shortly after the close animation.
        setTimeout(() => {
            const i = state.toasts.findIndex((x) => x.id === id)
            if (i !== -1) state.toasts.splice(i, 1)
        }, 200)
    }

    return { toasts: state.toasts, toast, dismiss }
}
