export function unwrap(payload) {
  if (payload && typeof payload === 'object' && 'data' in payload) {
    return payload.data
  }
  return payload
}

export function unwrapList(payload) {
  if (Array.isArray(payload)) {
    return payload
  }
  if (Array.isArray(payload?.data)) {
    return payload.data
  }
  return []
}

export function getErrorMessage(error, fallback = 'The request could not be completed.') {
  const data = error?.response?.data

  if (data?.errors && typeof data.errors === 'object') {
    const details = Object.entries(data.errors)
      .map(([field, messages]) => {
        const text = Array.isArray(messages) ? messages.join(' ') : String(messages)
        return `${field}: ${text}`
      })
      .filter(Boolean)
    if (details.length) {
      return details.join(' ')
    }
  }

  if (typeof data === 'string' && data.trim()) {
    return data
  }

  if (data?.message) {
    return data.message
  }

  if (error?.message) {
    return error.message
  }

  return fallback
}

export function formatDateTime(value) {
  if (!value) return '—'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return String(value)
  return new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
  }).format(date)
}

export function formatDate(value) {
  if (!value) return '—'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return String(value)
  return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' }).format(date)
}

export function prettyJson(value) {
  if (value === null || value === undefined) return ''
  if (typeof value === 'string') {
    try {
      return JSON.stringify(JSON.parse(value), null, 2)
    } catch {
      return value
    }
  }
  try {
    return JSON.stringify(value, null, 2)
  } catch {
    return String(value)
  }
}

const SENSITIVE_KEY_PATTERN =
  /(api[_-]?key|secret|password|passwd|token|credential|authorization|private[_-]?key|access[_-]?key)/i

export function redactSensitive(value, seen = new WeakSet()) {
  if (typeof value === 'string') {
    const trimmed = value.trim()
    if (
      (trimmed.startsWith('{') && trimmed.endsWith('}')) ||
      (trimmed.startsWith('[') && trimmed.endsWith(']'))
    ) {
      try {
        return redactSensitive(JSON.parse(trimmed), seen)
      } catch {
        return value
      }
    }
    return value
  }

  if (Array.isArray(value)) {
    return value.map((entry) => redactSensitive(entry, seen))
  }

  if (value && typeof value === 'object') {
    if (seen.has(value)) return '[circular]'
    seen.add(value)

    const output = {}
    for (const [key, entry] of Object.entries(value)) {
      output[key] = SENSITIVE_KEY_PATTERN.test(key)
        ? '[redacted]'
        : redactSensitive(entry, seen)
    }
    return output
  }

  return value
}

export function safeDisplayUrl(value) {
  if (!value) return ''

  try {
    const url = new URL(value)
    if (url.username || url.password) {
      url.username = ''
      url.password = ''
    }
    for (const key of [...url.searchParams.keys()]) {
      if (SENSITIVE_KEY_PATTERN.test(key)) {
        url.searchParams.delete(key)
      }
    }
    return url.toString()
  } catch {
    return String(value)
  }
}

export function asArray(value) {
  if (Array.isArray(value)) return value
  if (value === null || value === undefined || value === '') return []
  return [value]
}

export function titleCase(value) {
  if (!value) return '—'
  return String(value)
    .replace(/[_-]+/g, ' ')
    .replace(/\b\w/g, (character) => character.toUpperCase())
}

export function statusSeverity(status) {
  const normalized = String(status || '').toLowerCase()
  if (['success', 'connected', 'active', 'completed', 'passed', 'ok', 'synced'].includes(normalized)) {
    return 'success'
  }
  if (['running', 'pending', 'syncing', 'queued', 'changed'].includes(normalized)) {
    return 'info'
  }
  if (['partial', 'warning', 'degraded', 'unknown'].includes(normalized)) {
    return 'warn'
  }
  if (['failed', 'error', 'disconnected', 'removed_from_gateway'].includes(normalized)) {
    return 'danger'
  }
  return 'secondary'
}
