import api from './api'
import { unwrap, unwrapList } from './helpers'

export async function listGatewayCapabilities() {
  const { data } = await api.get('/gateway-capabilities')
  return unwrapList(data)
}

export async function listGatewayConnections() {
  const { data } = await api.get('/gateway-connections')
  return unwrapList(data)
}

export async function getGatewayConnection(id) {
  const { data } = await api.get(`/gateway-connections/${id}`)
  return unwrap(data)
}

export async function createGatewayConnection(payload) {
  const { data } = await api.post('/gateway-connections', payload)
  return unwrap(data)
}

export async function updateGatewayConnection(id, payload) {
  const { data } = await api.put(`/gateway-connections/${id}`, payload)
  return unwrap(data)
}

export async function deleteGatewayConnection(id) {
  const { data } = await api.delete(`/gateway-connections/${id}`)
  return data
}

export async function testGatewayConnection(id) {
  const { data } = await api.post(`/gateway-connections/${id}/test`)
  return unwrap(data)
}

export async function syncGatewayConnection(id) {
  const { data } = await api.post(`/gateway-connections/${id}/sync`)
  return unwrap(data)
}

export async function listSyncRuns(id) {
  const { data } = await api.get(`/gateway-connections/${id}/sync-runs`)
  return unwrapList(data)
}
