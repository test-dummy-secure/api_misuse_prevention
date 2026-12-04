import { onBeforeUnmount, onMounted } from 'vue'

export function useAutoRefresh(callback, intervalMs = 15000) {
  let timer = null

  const start = () => {
    stop()
    timer = setInterval(() => {
      if (document.visibilityState === 'visible') callback()
    }, intervalMs)
  }

  const stop = () => {
    if (timer) {
      clearInterval(timer)
      timer = null
    }
  }

  onMounted(start)
  onBeforeUnmount(stop)

  return { start, stop }
}
