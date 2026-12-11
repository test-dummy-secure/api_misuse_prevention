import api from './api'
import { unwrap, unwrapList } from './helpers'

export async function listProjects() {
  const { data } = await api.get('/projects')
  return unwrapList(data)
}

export async function getProject(id) {
  const { data } = await api.get(`/projects/${id}`)
  return unwrap(data)
}

export async function createProject(payload) {
  const { data } = await api.post('/projects', payload)
  return unwrap(data)
}

export async function updateProject(id, payload) {
  const { data } = await api.put(`/projects/${id}`, payload)
  return unwrap(data)
}

export async function deleteProject(id) {
  const { data } = await api.delete(`/projects/${id}`)
  return data
}

export async function listEnvironments(projectId) {
  const { data } = await api.get(`/projects/${projectId}/environments`)
  return unwrapList(data)
}

export async function getProjectCoverage(projectId) {
  const { data } = await api.get(`/projects/${projectId}/coverage`)
  return data
}

export async function createEnvironment(projectId, payload) {
  const { data } = await api.post(`/projects/${projectId}/environments`, payload)
  return unwrap(data)
}

export async function getEnvironment(id) {
  const { data } = await api.get(`/environments/${id}`)
  return unwrap(data)
}

export async function updateEnvironment(id, payload) {
  const { data } = await api.put(`/environments/${id}`, payload)
  return unwrap(data)
}

export async function deleteEnvironment(id) {
  const { data } = await api.delete(`/environments/${id}`)
  return data
}
