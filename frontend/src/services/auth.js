import api from './api'
import { unwrap } from './helpers'

export async function login(credentials) {
  const { data } = await api.post('/auth/login', credentials)
  return unwrap(data)
}

export async function register(payload) {
  const { data } = await api.post('/auth/register', payload)
  return unwrap(data)
}

export async function logout() {
  const { data } = await api.post('/auth/logout')
  return data
}

export async function me() {
  const { data } = await api.get('/auth/me')
  const payload = unwrap(data)
  return payload?.user ?? payload
}
