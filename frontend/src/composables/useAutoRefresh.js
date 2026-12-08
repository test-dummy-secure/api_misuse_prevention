import { onBeforeUnmount, onMounted } from 'vue'

export function useAutoRefresh(callback, { cooldownMs = 3000 } = {}) {
  let inFlight = false
  let lastRun = 0

  const tick = async () => {
    if (inFlight || document.visibilityState !== 'visible') return
    const now = Date.now()
    if (now - lastRun < cooldownMs) return
    inFlight = true
    lastRun = now
    try {
      await callback()
    } finally {
      inFlight = false
    }
  }

  const onVisibility = () => {
    if (document.visibilityState === 'visible') tick()
  }

  onMounted(() => {
    window.addEventListener('focus', tick)
    document.addEventListener('visibilitychange', onVisibility)
  })

  onBeforeUnmount(() => {
    window.removeEventListener('focus', tick)
    document.removeEventListener('visibilitychange', onVisibility)
  })

  return { refresh: tick }
}
