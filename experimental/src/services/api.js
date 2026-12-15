import axios from 'axios'

// Create axios instance with default config
const api = axios.create({
  baseURL: window.STRABO_CONFIG?.apiPath || '/expdb',
  headers: {
    'Content-Type': 'application/json'
  },
  withCredentials: true // Include cookies for session auth
})

// Response interceptor for error handling
api.interceptors.response.use(
  response => response.data,
  error => {
    console.error('API Error:', error.response?.data || error.message)

    // Handle session expiry
    if (error.response?.status === 401) {
      window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
    }

    return Promise.reject(error)
  }
)

// A refused save as an Error carrying the server's own words: .refused is
// true for "someone else saved first" (409) and "not allowed" (403), where
// trying again does not help and the message says what to do.
async function saveError(response, fallback) {
  const err = new Error(fallback)
  err.status = response.status
  try {
    const body = await response.json()
    if (body && body.error && (response.status === 409 || response.status === 403 || response.status === 410)) {
      err.message = body.error
      err.refused = true
      err.conflict = response.status === 409
      err.deleted = response.status === 410
      err.body = body
    }
    if (body && body.moved) {
      // The project left the research group, which has a copy of it
      err.moved = body.error
    }
  } catch (e) {
    // not JSON: keep the fallback
  }
  return err
}

// Project Service
export const projectService = {
  // Get all user's projects
  list: async () => {
    const response = await fetch('/experimental/api/get_projects.php', {
      credentials: 'include'
    })
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      throw new Error('Failed to fetch projects')
    }
    const data = await response.json()
    return data.projects
  },

  // Get single project with experiments
  get: async (ppk) => {
    const response = await fetch(`/experimental/api/get_project.php?id=${ppk}`, {
      credentials: 'include'
    })
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      throw new Error('Failed to fetch project')
    }
    return response.json()
  },

  // Create new project
  create: async (data) => {
    const response = await fetch('/experimental/api/save_project.php', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        name: data.name,
        description: data.description || ''
      })
    })
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      throw new Error('Failed to create project')
    }
    return response.json()
  },

  // Update existing project
  update: async (ppk, data) => {
    const response = await fetch('/experimental/api/save_project.php', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        pkey: ppk,
        name: data.name,
        description: data.description || ''
      })
    })
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      throw new Error('Failed to update project')
    }
    return response.json()
  },

  // Delete project
  delete: async (ppk) => {
    const response = await fetch(`/experimental/api/delete_project.php?id=${ppk}`, {
      method: 'POST',
      credentials: 'include'
    })
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      throw await saveError(response, 'Failed to delete project')
    }
    return response.json()
  },

  // Download project as JSON
  download: (ppk) => {
    window.location.href = `/experimental/api/download_project.php?id=${ppk}`
  }
}

// Experiment Service
export const experimentService = {
  // Get single experiment with all LAPS data
  get: async (e) => {
    const response = await fetch(`/experimental/api/get_experiment.php?id=${e}`, {
      credentials: 'include'
    })
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      throw new Error('Failed to fetch experiment')
    }
    return response.json()
  },

  // Create new experiment
  create: async (ppk, data = {}) => {
    const response = await fetch('/experimental/api/save_experiment.php', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        project_pkey: ppk,
        experiment_id: data.experiment_id || '',
        data: data.data || {}
      })
    })
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      throw await saveError(response, 'Failed to create experiment')
    }
    return response.json()
  },

  // Update existing experiment
  update: async (e, data) => {
    const response = await fetch('/experimental/api/save_experiment.php', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(data.sections
        ? {
            pkey: e,
            experiment_id: data.experiment_id || '',
            // Only the sections that were changed, each with the token it had
            // when the page loaded it: the server saves the ones nobody else
            // changed in the meantime and refuses the others
            sections: data.sections,
            section_tokens: data.section_tokens || {}
          }
        : {
            pkey: e,
            experiment_id: data.experiment_id || '',
            data: data.data || {},
            // What get_experiment.php gave: the server refuses the save (409)
            // when someone else saved this experiment in the meantime
            save_token: data.save_token || ''
          })
    })
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      const err = await saveError(response, 'Failed to update experiment')
      if (response.status === 404) {
        // Gone, or no longer mine to open: trying again does not help
        err.refused = true
        err.gone = true
        err.message = err.moved || 'This experiment is no longer available to you: it or its project was deleted, an earlier version of the project was restored, or your access changed. Your changes could not be saved. Download your version to keep it.'
      }
      throw err
    }
    return response.json()
  },

  // Tell the server this person has the experiment open for editing, and
  // learn who else has, and what was saved since (see api/editing.php).
  // Answers null when the experiment is gone or not theirs to change.
  editing: async (e) => {
    const response = await fetch('/experimental/api/editing.php', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ pkey: e, action: 'here' })
    })
    if (response.status === 404) return null
    if (!response.ok) throw new Error('Failed to check who is editing')
    return response.json()
  },

  // The edit page is closing (works while the page unloads)
  editingGone: (e) => {
    const body = JSON.stringify({ pkey: e, action: 'gone' })
    if (navigator.sendBeacon) {
      navigator.sendBeacon('/experimental/api/editing.php', body)
    } else {
      fetch('/experimental/api/editing.php', { method: 'POST', credentials: 'include', keepalive: true, body })
    }
  },

  // Delete experiment
  delete: async (e) => {
    const response = await fetch(`/experimental/api/delete_experiment.php?id=${e}`, {
      method: 'POST',
      credentials: 'include'
    })
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      throw await saveError(response, 'Failed to delete experiment')
    }
    return response.json()
  },

  // Download experiment as JSON
  download: (e) => {
    window.location.href = `/experimental/api/download_experiment.php?id=${e}`
  }
}

// Facility Service
export const facilityService = {
  // Get all facilities with their apparatuses (includes permission flags)
  listWithApparatuses: async () => {
    const response = await fetch('/experimental/api/get_facilities.php', {
      credentials: 'include'
    })
    return response.json()
  },

  // Get single facility (guest-friendly)
  get: async (f) => {
    const response = await fetch(`/experimental/api/get_facility.php?id=${f}`, {
      credentials: 'include'
    })
    return response.json()
  },

  // Create new facility
  create: async (data) => {
    const response = await fetch('/experimental/api/save_facility.php', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(data)
    })
    return response.json()
  },

  // Update existing facility
  update: async (f, data) => {
    const response = await fetch('/experimental/api/save_facility.php', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ...data, pkey: f })
    })
    return response.json()
  },

  delete: (f) => api.delete(`/facility/${f}`)
}

// Apparatus Service
export const apparatusService = {
  list: () => api.get('/apparatuses'),

  listByFacility: (f) => api.get(`/facility/${f}/apparatuses`),

  // Get single apparatus (guest-friendly)
  get: async (a) => {
    const response = await fetch(`/experimental/api/get_apparatus.php?id=${a}`, {
      credentials: 'include'
    })
    return response.json()
  },

  // Create new apparatus
  create: async (f, data) => {
    const response = await fetch('/experimental/api/save_apparatus.php', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ...data, facility_pkey: f })
    })
    return response.json()
  },

  // Update existing apparatus
  update: async (a, data) => {
    const response = await fetch('/experimental/api/save_apparatus.php', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ...data, pkey: a })
    })
    return response.json()
  },

  delete: (a) => api.delete(`/apparatus/${a}`)
}

// File Upload Service
export const uploadService = {
  upload: (file, type = 'document') => {
    const formData = new FormData()
    formData.append('file', file)
    formData.append('type', type)

    return api.post('/upload', formData, {
      headers: {
        'Content-Type': 'multipart/form-data'
      }
    })
  }
}

// Bulk Load Service - for loading data from various sources
export const bulkLoadService = {
  // Get all user's experiments for "Load from Previous Experiment" feature
  getMyExperiments: async () => {
    const response = await fetch('/experimental/api/get_my_experiments.php', {
      credentials: 'include'
    })
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      throw new Error('Failed to fetch experiments')
    }
    return response.json()
  },

  // Get example experiment data for "New User? Load Example Data" feature
  getExampleData: async () => {
    const response = await fetch('/experimental/data/example_experiment.json')
    if (!response.ok) {
      throw new Error('Failed to load example data')
    }
    return response.json()
  },

  // Get all facilities with apparatuses for apparatus repository selection
  getApparatusList: async () => {
    const response = await fetch('/experimental/api/get_apparatus_list.php', {
      credentials: 'include'
    })
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      throw new Error('Failed to fetch apparatus list')
    }
    return response.json()
  },

  // Get single facility from apparatus repository
  getApprepoFacility: async (id) => {
    const response = await fetch(`/experimental/api/get_apprepo_facility.php?id=${id}`, {
      credentials: 'include'
    })
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      throw new Error('Failed to fetch facility')
    }
    return response.json()
  },

  // Get single apparatus from apparatus repository
  getApprepoApparatus: async (id) => {
    const response = await fetch(`/experimental/api/get_apprepo_apparatus.php?id=${id}`, {
      credentials: 'include'
    })
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      throw new Error('Failed to fetch apparatus')
    }
    return response.json()
  }
}

// StraboSamples Link Service - "Link Sample From StraboSamples" picker
export const sampleLinkService = {
  // List the user's StraboSamples spine samples (own + collaborated) with
  // picker flags (has_field_data / has_micro_data / experimental_link_count)
  // plus viewer_pkey to tell own from collaborated rows.
  // With a project (pkey): the samples that can be linked in that project
  // (linkable, owner_name, group; see experimental/lib/exp_samples.php).
  getMySamples: async (project = null) => {
    const response = await fetch('/experimental/api/get_my_samples.php' + (project ? `?project=${encodeURIComponent(project)}` : ''), {
      credentials: 'include'
    })
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      throw new Error('Failed to fetch StraboSamples list')
    }
    return response.json()
  },

  // Full spine record for prefill after a picker selection. Returns null on
  // 404 (sample gone or not readable) so callers can degrade gracefully.
  // project: as for getMySamples.
  getSample: async (id, owner = null, project = null) => {
    const params = new URLSearchParams({ id })
    if (owner) params.set('owner', owner)
    if (project) params.set('project', project)
    const response = await fetch(`/experimental/api/get_sample.php?${params.toString()}`, {
      credentials: 'include'
    })
    if (response.status === 404) {
      return null
    }
    if (!response.ok) {
      if (response.status === 401) {
        window.location.href = '/login?redirect=' + encodeURIComponent(window.location.pathname)
      }
      throw new Error('Failed to fetch sample')
    }
    const data = await response.json()
    return data.sample || null
  }
}

export default api
