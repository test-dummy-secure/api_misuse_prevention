export const TOKEN_KEY = 'api_security_token'
export const USER_KEY = 'api_security_user'

export function readStoredUser() {
  try {
    const raw = localStorage.getItem(USER_KEY)
    return raw ? JSON.parse(raw) : null
  } catch {
    return null
  }
}
