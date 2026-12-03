import api from './api'

export async function listDiscoveredApis(params = {}) {
  const { data } = await api.get('/discovered-apis', { params })

  if (Array.isArray(data)) {
    return { items: data, meta: null, links: null }
  }

  return {
    items: Array.isArray(data?.data) ? data.data : [],
    meta: data?.meta ?? null,
    links: data?.links ?? null,
  }
}
