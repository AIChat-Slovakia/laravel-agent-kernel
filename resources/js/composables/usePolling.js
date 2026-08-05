import { ref, onUnmounted } from 'vue'

/**
 * Composable for polling a URL at a set interval with automatic cleanup.
 *
 * @param {Function} fetchFn - Async function to call on each poll tick
 * @param {number} intervalMs - Polling interval in milliseconds (default 5000)
 * @returns {Object} Polling control methods and state
 */
export function usePolling(fetchFn, intervalMs = 5000) {
    const isPolling = ref(false)
    const error = ref(null)
    const lastUpdated = ref(null)
    let timer = null

    /**
     * Start polling.
     */
    function start() {
        if (isPolling.value) return
        isPolling.value = true
        tick()
    }

    /**
     * Stop polling.
     */
    function stop() {
        isPolling.value = false
        if (timer) {
            clearTimeout(timer)
            timer = null
        }
    }

    /**
     * Execute one tick of the poll.
     */
    async function tick() {
        if (!isPolling.value) return

        try {
            await fetchFn()
            error.value = null
            lastUpdated.value = new Date()
        } catch (e) {
            error.value = e.message
        }

        if (isPolling.value) {
            timer = setTimeout(tick, intervalMs)
        }
    }

    // Automatically stop polling when component is unmounted
    onUnmounted(() => {
        stop()
    })

    return {
        isPolling,
        error,
        lastUpdated,
        start,
        stop,
    }
}
