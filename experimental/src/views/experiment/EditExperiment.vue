<template>
  <div>
    <div v-if="loading" class="text-center py-12">
      <p class="text-strabo-text-secondary">Loading experiment...</p>
    </div>

    <div v-else-if="error" class="text-center py-12">
      <p class="text-red-500 mb-4">{{ error }}</p>
      <a href="/my_experimental_data" class="btn-secondary">Back to My Data</a>
    </div>

    <template v-else>
      <!-- Action buttons (top right) -->
      <div class="flex justify-end px-4 mb-4 gap-2">
        <a
          v-if="experimentUuid"
          :href="`/experimental/overview_experiment.php?u=${experimentUuid}`"
          target="_blank"
          class="download-btn"
          title="Overview"
        >
          <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
          </svg>
        </a>
        <button
          v-if="hasData"
          @click="handleDownload"
          class="download-btn"
          title="Download Experiment"
        >
          <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
          </svg>
        </button>
      </div>

      <!-- Other people in this experiment -->
      <div v-if="gone || others.length > 0 || changedUnderMe.length > 0" class="max-w-3xl mx-auto px-4 mb-4">
        <div v-if="gone" class="collab-note collab-warn" role="alert">
          This experiment is no longer available to you: it or its project was deleted, an earlier version of the
          project was restored, or your access changed. Download your version to keep what you entered.
        </div>
        <div v-if="!gone && others.length > 0" class="collab-note" role="status">
          <span v-for="(o, i) in others" :key="o.name">{{ i > 0 ? (i === others.length - 1 ? ' and ' : ', ') : '' }}<strong>{{ o.name }}</strong></span>
          {{ others.length === 1 ? 'is' : 'are' }} also editing this experiment
          ({{ others.length === 1 ? openedText(others[0].minutes) : 'open now' }}).
          Each section is saved on its own, so you can work in different sections at the same time.
        </div>
        <div v-for="c in changedUnderMe" :key="c.section" class="collab-note collab-warn" role="alert">
          <strong>{{ c.name || 'Someone else' }}</strong> saved <strong>{{ c.label }}</strong>{{ c.at ? ' (' + c.at + ' UTC)' : '' }}
          after you opened it, and you have changed that section too. Your version of it will not be saved over theirs.
          Download your version to keep it, then open the experiment again and enter your changes there.
        </div>
      </div>

      <!-- Centered Header -->
      <div class="text-center mb-6">
        <h1 class="page-title">Edit Experiment</h1>
        <p v-if="projectName" class="page-subtitle">Project: {{ projectName }}</p>
      </div>

      <!-- Experiment ID field -->
      <div class="max-w-3xl mx-auto px-4 mb-6">
        <div class="form-section">
          <label for="experimentId" class="form-label">Experiment ID<span class="text-red-500">*</span></label>
          <InputText
            id="experimentId"
            v-model="experimentId"
            placeholder="Enter experiment identifier..."
            class="w-full"
          />
        </div>
      </div>

      <!-- Bulk Load Bar (edit mode - no example data button) -->
      <BulkLoadBar
        mode="edit"
        @load-from-previous="showChooseExperimentModal = true; chooseExperimentDataType = 'all'"
        @load-from-json="handleLoadFromJson"
      />

      <!-- Section Tiles -->
      <ExperimentTiles
        :experiment-data="experimentData"
        @open-section="handleOpenSection"
      />

      <!-- Spacer so content isn't hidden behind the fixed save bar -->
      <div class="h-28"></div>

      <!-- Sticky save bar -->
      <SaveBar
        :dirty="isDirty"
        :saving="saving"
        save-label="Save Changes"
        clean-text="All changes saved"
        @save="handleSave"
        @cancel="handleCancel"
      />

      <!-- Unsaved-changes prompt when leaving the page -->
      <UnsavedChangesDialog
        :visible="showLeaveDialog"
        :saving="saving"
        @save="handleLeaveSave"
        @discard="handleLeaveDiscard"
        @stay="handleLeaveStay"
      />

      <!-- Section Modals -->
      <SectionModal
        v-if="activeSection"
        :section="activeSection"
        :data="getSectionData(activeSection)"
        :readonly="false"
        :selected-features="getSelectedFeatures()"
        @close="activeSection = null"
        @save="handleSectionSave"
        @load-from-previous="handleSectionLoadFromPrevious"
        @load-from-json="handleSectionLoadFromJson"
        @load-from-repository="showChooseApparatusModal = true"
        @clear="handleSectionClear"
      />

      <!-- Download Modal -->
      <DownloadModal
        :visible="showDownloadModal"
        :data="downloadData"
        :filename="experimentId"
        :experiment-pkey="props.e"
        @close="showDownloadModal = false"
      />

      <!-- Choose Experiment Modal (for bulk load from previous) -->
      <ChooseExperimentModal
        :visible="showChooseExperimentModal"
        :data-type="chooseExperimentDataType"
        @close="showChooseExperimentModal = false"
        @select="handleExperimentSelected"
      />

      <!-- Choose Apparatus Modal (for loading from repository) -->
      <ChooseApparatusModal
        :visible="showChooseApparatusModal"
        @close="showChooseApparatusModal = false"
        @select="handleApparatusSelected"
      />
    </template>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick, provide } from 'vue'
import { useRouter, onBeforeRouteLeave } from 'vue-router'
import { useToast } from 'primevue/usetoast'
import InputText from 'primevue/inputtext'
import ExperimentTiles from '@/components/ExperimentTiles.vue'
import SectionModal from '@/components/SectionModal.vue'
import DownloadModal from '@/components/DownloadModal.vue'
import BulkLoadBar from '@/components/BulkLoadBar.vue'
import ChooseExperimentModal from '@/components/ChooseExperimentModal.vue'
import ChooseApparatusModal from '@/components/ChooseApparatusModal.vue'
import SaveBar from '@/components/SaveBar.vue'
import UnsavedChangesDialog from '@/components/UnsavedChangesDialog.vue'
import { useUnsavedChanges } from '@/composables/useUnsavedChanges'
import { experimentService, bulkLoadService } from '@/services/api'

const props = defineProps({
  e: String
})

const router = useRouter()
const toast = useToast()

const loading = ref(true)
const error = ref(null)
const saving = ref(false)
const experimentId = ref('')
const experimentUuid = ref('')
const projectName = ref('')
const activeSection = ref(null)
const showDownloadModal = ref(false)

// Bulk load modal states
const showChooseExperimentModal = ref(false)
const showChooseApparatusModal = ref(false)
const chooseExperimentDataType = ref('all')

const experimentData = ref({
  facility: {},
  apparatus: {},
  daq: {},
  sample: {},
  experiment: {},
  data: {}
})

// The experiment is saved by section: only the sections this person changed
// are sent, each with the token it had when the page loaded it, so two people
// in different sections never get in each other's way (lib/exp_sections.php).
const SECTIONS = ['facility_apparatus', 'daq', 'sample', 'setup', 'protocol', 'data']
// The section a form of this page belongs to
const SECTION_OF_FORM = { facilityApparatus: 'facility_apparatus', daq: 'daq', sample: 'sample', experiment: 'setup', protocol: 'protocol', data: 'data' }
const sectionValue = (section) => {
  const d = experimentData.value
  if (section === 'facility_apparatus') return { facility: d.facility || {}, apparatus: d.apparatus || {} }
  if (section === 'setup') {
    // The experiment's ID lives here (kept in step with the field on this page)
    const { protocol, ...setup } = d.experiment || {}
    return setup
  }
  if (section === 'protocol') return d.experiment?.protocol || []
  return d[section] || {}
}
// What each section looked like when it was loaded or last saved
const sectionBaseline = ref({})
const sectionTokens = ref({})
const setBaseline = (sections = SECTIONS) => {
  const next = { ...sectionBaseline.value }
  sections.forEach(s => { next[s] = JSON.stringify(sectionValue(s)) })
  sectionBaseline.value = next
}
const dirtySections = () => SECTIONS.filter(s =>
  sectionBaseline.value[s] !== undefined && JSON.stringify(sectionValue(s)) !== sectionBaseline.value[s])

// Unsaved-changes tracking: the changed sections (none = clean). The baseline
// is set after load and after a save.
const serializeState = () => {
  const changed = {}
  dirtySections().forEach(s => { changed[s] = JSON.stringify(sectionValue(s)) })
  return JSON.stringify(changed)
}
const { isDirty, markSaved, suppressGuards } = useUnsavedChanges(serializeState)
const showLeaveDialog = ref(false)
let pendingRoute = null

// Sync experimentId (front page) with experiment.id (Experimental Setup form)
watch(experimentId, (newVal) => {
  if (!experimentData.value.experiment) {
    experimentData.value.experiment = {}
  }
  experimentData.value.experiment.id = newVal
})

// Helper to check if an object has any non-empty values
const hasNonEmptyData = (obj) => {
  if (!obj || typeof obj !== 'object') return false
  return Object.values(obj).some(val => {
    if (Array.isArray(val)) return val.length > 0
    if (typeof val === 'object' && val !== null) return hasNonEmptyData(val)
    return val !== '' && val !== null && val !== undefined
  })
}

// Check if there's any data to download
const hasData = computed(() => {
  return experimentId.value.trim() !== '' ||
    hasNonEmptyData(experimentData.value.facility) ||
    hasNonEmptyData(experimentData.value.apparatus) ||
    hasNonEmptyData(experimentData.value.daq) ||
    hasNonEmptyData(experimentData.value.sample) ||
    hasNonEmptyData(experimentData.value.experiment) ||
    hasNonEmptyData(experimentData.value.data)
})

// Data for download modal
const downloadData = computed(() => ({
  experiment_id: experimentId.value,
  ...experimentData.value
}))

// Open download modal
const handleDownload = () => {
  showDownloadModal.value = true
}

// Sent back with the save, so a save over someone else's newer save is refused
const saveToken = ref('')
// Set when the project belongs to someone else (a research group member
// works in it): the sample picker then offers the owner's samples
const sampleOwner = ref(null)
provide('sampleOwner', sampleOwner)

onMounted(async () => {
  if (!props.e) {
    error.value = 'Experiment ID is required'
    loading.value = false
    return
  }

  try {
    const experiment = await experimentService.get(props.e)

    if (!experiment.can_edit) {
      error.value = 'You do not have permission to edit this experiment'
      loading.value = false
      return
    }

    experimentId.value = experiment.experiment_id || ''
    experimentUuid.value = experiment.uuid || ''
    projectName.value = experiment.project_name || ''
    saveToken.value = experiment.save_token || ''
    sectionTokens.value = experiment.section_tokens || {}
    sampleOwner.value = experiment.is_owner === false
      ? { project: experiment.project_pkey, name: experiment.project_owner_name || '' }
      : null

    // Load LAPS data
    if (experiment.data) {
      experimentData.value = {
        facility: experiment.data.facility || {},
        apparatus: experiment.data.apparatus || {},
        daq: experiment.data.daq || {},
        sample: experiment.data.sample || {},
        experiment: experiment.data.experiment || {},
        data: experiment.data.data || {}
      }
    }
  } catch (err) {
    error.value = 'Failed to load experiment'
    console.error(err)
  } finally {
    loading.value = false
  }

  // Let the experimentId → experiment.id sync watcher settle, then baseline
  await nextTick()
  setBaseline()
  markSaved()

  if (!error.value) {
    checkEditing()
    editingTimer = setInterval(checkEditing, 30000)
    window.addEventListener('pagehide', leaveEditing)
  }
})

// ===== Other people in this experiment =====

// Who else has it open for editing now: [{ name, minutes }]
const others = ref([])
// Sections someone else saved that this person has changed too: [{ section, label, name, at }]
const changedUnderMe = ref([])
// The experiment is gone, or no longer this person's to change
const gone = ref(false)
let editingTimer = null
let checking = false

const openedText = (minutes) => {
  if (minutes < 1) return 'opened just now'
  if (minutes < 60) return `opened ${minutes} ${minutes === 1 ? 'minute' : 'minutes'} ago`
  const hours = Math.floor(minutes / 60)
  return `opened ${hours} ${hours === 1 ? 'hour' : 'hours'} ago`
}

const leaveEditing = () => {
  if (editingTimer) {
    clearInterval(editingTimer)
    editingTimer = null
  }
  window.removeEventListener('pagehide', leaveEditing)
  if (!gone.value && props.e) experimentService.editingGone(props.e)
}
onBeforeUnmount(leaveEditing)

// Every half minute: say "still here", and take in what others saved. A
// section they saved that is untouched here is shown as they saved it; one
// that was changed here too is named in a warning, and left alone.
const checkEditing = async () => {
  if (checking || saving.value || gone.value) return
  checking = true
  try {
    const state = await experimentService.editing(props.e)
    if (state === null) {
      gone.value = true
      others.value = []
      leaveEditing()
      return
    }
    others.value = state.others || []

    const serverTokens = state.section_tokens || {}
    const moved = SECTIONS.filter(s => serverTokens[s] && serverTokens[s] !== sectionTokens.value[s])
    if (moved.length === 0 || saving.value) return

    const dirty = dirtySections()
    const openHere = activeSection.value ? SECTION_OF_FORM[activeSection.value] : null
    const mine = moved.filter(s => dirty.includes(s))
    // An untouched section whose form is open waits for the next round
    const take = moved.filter(s => !dirty.includes(s) && s !== openHere)

    changedUnderMe.value = mine.map(s => ({
      section: s,
      label: state.section_saved?.[s]?.label || s,
      name: state.section_saved?.[s]?.name || '',
      at: state.section_saved?.[s]?.at || ''
    }))

    if (take.length > 0) {
      const fresh = await experimentService.get(props.e)
      if (saving.value) return
      const data = fresh.data || {}
      // Taken only if still untouched now
      const stillClean = take.filter(s => !dirtySections().includes(s) && s !== (activeSection.value ? SECTION_OF_FORM[activeSection.value] : null))
      stillClean.forEach(s => {
        if (s === 'facility_apparatus') {
          experimentData.value.facility = data.facility || {}
          experimentData.value.apparatus = data.apparatus || {}
        } else if (s === 'setup') {
          const { protocol, ...setup } = data.experiment || {}
          const keptProtocol = experimentData.value.experiment?.protocol
          experimentData.value.experiment = keptProtocol !== undefined ? { ...setup, protocol: keptProtocol } : setup
          experimentId.value = fresh.experiment_id || ''
          experimentData.value.experiment.id = experimentId.value
        } else if (s === 'protocol') {
          if (!experimentData.value.experiment) experimentData.value.experiment = {}
          experimentData.value.experiment.protocol = data.experiment?.protocol || []
        } else {
          experimentData.value[s] = data[s] || {}
        }
      })
      await nextTick()
      setBaseline(stillClean)
      const tokens = { ...sectionTokens.value }
      stillClean.forEach(s => { tokens[s] = (fresh.section_tokens || {})[s] })
      sectionTokens.value = tokens
      if (stillClean.length > 0) {
        const names = [...new Set(stillClean.map(s => state.section_saved?.[s]?.name).filter(Boolean))]
        toast.add({
          severity: 'info',
          summary: 'Updated',
          detail: `${names.length > 0 ? names.join(' and ') : 'Someone else'} saved ${stillClean.map(s => state.section_saved?.[s]?.label || s).join(', ')}. This page now shows it.`,
          life: 6000
        })
      }
    }
  } catch (err) {
    // A missed round is not worth a message; the next one tries again
    console.error('Failed to check who is editing:', err)
  } finally {
    checking = false
  }
}

// Guard in-app navigation away from unsaved changes (browser/tab close and
// full-page links are covered by the composable's beforeunload handler)
onBeforeRouteLeave((to) => {
  if (!isDirty.value) return true
  pendingRoute = to
  showLeaveDialog.value = true
  return false
})

const navigateToHub = () => {
  suppressGuards()
  window.location.href = '/my_experimental_data.php'
}

const handleCancel = () => {
  if (!isDirty.value) {
    navigateToHub()
    return
  }
  showLeaveDialog.value = true
}

const handleLeaveSave = async () => {
  showLeaveDialog.value = false
  pendingRoute = null
  await handleSave()
}

const handleLeaveDiscard = () => {
  showLeaveDialog.value = false
  if (pendingRoute) {
    const target = pendingRoute
    pendingRoute = null
    suppressGuards()
    router.push(target)
  } else {
    navigateToHub()
  }
}

const handleLeaveStay = () => {
  showLeaveDialog.value = false
  pendingRoute = null
}

const handleOpenSection = (section) => {
  activeSection.value = section
}

const getSectionData = (section) => {
  if (section === 'facilityApparatus') {
    return {
      facility: experimentData.value.facility,
      apparatus: experimentData.value.apparatus
    }
  }
  if (section === 'protocol') {
    return experimentData.value.experiment?.protocol || []
  }
  return experimentData.value[section] || {}
}

// Get selected features from experimental setup for protocol step dropdown
const getSelectedFeatures = () => {
  // Features are stored in experiment.features (from experimental setup form)
  const features = experimentData.value.experiment?.features
  if (Array.isArray(features) && features.length > 0) {
    return features
  }
  return []
}

const handleSectionSave = (section, data) => {
  if (section === 'facilityApparatus') {
    experimentData.value.facility = data.facility || {}
    experimentData.value.apparatus = data.apparatus || {}
  } else if (section === 'protocol') {
    if (!experimentData.value.experiment) {
      experimentData.value.experiment = {}
    }
    experimentData.value.experiment.protocol = data
  } else if (section === 'experiment') {
    // Merge experiment data, preserving protocol (which is a separate UI section)
    const existingProtocol = experimentData.value.experiment?.protocol
    experimentData.value.experiment = {
      ...data,
      protocol: existingProtocol || []
    }
  } else {
    experimentData.value[section] = data
  }

  // Sync experiment.id back to the front page experimentId field
  if (section === 'experiment' && data.id) {
    experimentId.value = data.id
  }

  activeSection.value = null
}

// Validate experiment before saving
const validateExperiment = () => {
  const errors = []

  // Experiment ID is required
  if (!experimentId.value || experimentId.value.trim() === '') {
    errors.push('Experiment ID cannot be blank.')
  }

  // Facility/Apparatus info is required
  const hasFacilityData = experimentData.value.facility &&
    (experimentData.value.facility.name || experimentData.value.facility.type)
  const hasApparatusData = experimentData.value.apparatus &&
    (experimentData.value.apparatus.name || experimentData.value.apparatus.type)

  if (!hasFacilityData && !hasApparatusData) {
    errors.push('Facility & Apparatus info cannot be blank.')
  }

  return errors
}

const handleSave = async () => {
  // Validate before saving
  const errors = validateExperiment()
  if (errors.length > 0) {
    toast.add({
      severity: 'error',
      summary: 'Validation Error',
      detail: errors.join('\n'),
      life: 5000
    })
    return
  }

  saving.value = true

  try {
    // Only the sections that were changed here
    const changed = dirtySections()
    const sections = {}
    const tokens = {}
    changed.forEach(s => {
      sections[s] = sectionValue(s)
      if (sectionTokens.value[s]) tokens[s] = sectionTokens.value[s]
    })
    const result = await experimentService.update(props.e, {
      experiment_id: experimentId.value,
      sections,
      section_tokens: tokens
    })

    // What was saved is the new starting point for those sections
    const saved = result.saved || []
    setBaseline(saved)
    const next = { ...sectionTokens.value }
    saved.forEach(s => { next[s] = (result.section_tokens || {})[s] })
    sectionTokens.value = next
    if (result.save_token) saveToken.value = result.save_token

    if (result.partial) {
      // Some sections were saved, some were changed by someone else first:
      // stay here, with what was not saved still on the page
      toast.add({
        severity: 'warn',
        summary: 'Partly Saved',
        detail: result.message
      })
      saving.value = false
      return
    }

    // Saved — disarm the unsaved-changes guards before the redirect
    markSaved()
    suppressGuards()

    // Show success toast
    toast.add({
      severity: 'success',
      summary: 'Changes Saved',
      detail: 'Your experiment has been updated successfully.',
      life: 2000
    })

    // Redirect to My Experimental Data after brief delay
    setTimeout(() => {
      window.location.href = '/my_experimental_data.php'
    }, 1500)
  } catch (err) {
    console.error('Failed to save experiment:', err)
    if (err.refused) {
      // Someone else saved first, or this is not mine to change: the
      // message says what to do, and stays until it is closed
      toast.add({
        severity: 'error',
        summary: err.conflict ? 'Not Saved: Someone Else Saved First' : (err.deleted ? 'Not Saved: Experiment Deleted' : 'Not Saved'),
        detail: err.message
      })
      if (err.deleted || err.gone) {
        gone.value = true
        leaveEditing()
      }
    } else {
      toast.add({
        severity: 'error',
        summary: 'Error',
        detail: 'Failed to save experiment. Please try again.',
        life: 5000
      })
    }
    saving.value = false
  }
}

// ===== Bulk Load Handlers =====

// Load from JSON file (top-level)
const handleLoadFromJson = (data) => {
  loadExperimentData(data, 'all')
}

// Handle experiment selected from ChooseExperimentModal
const handleExperimentSelected = ({ dataType, data }) => {
  loadExperimentData(data, dataType)
}

// Handle apparatus selected from ChooseApparatusModal
const handleApparatusSelected = ({ facility, apparatus }) => {
  experimentData.value.facility = facility || {}
  experimentData.value.apparatus = apparatus || {}
}

// Core function to load experiment data into the form
const loadExperimentData = (inData, dataType) => {
  // Handle nested data structure from API (experiment.data contains LAPS sections)
  // vs flat structure from JSON file (LAPS sections at root)
  const lapsData = inData.data && (inData.data.facility || inData.data.apparatus || inData.data.daq || inData.data.sample || inData.data.experiment || inData.data.data)
    ? inData.data  // API format: { data: { facility: {...}, ... } }
    : inData       // JSON file format: { facility: {...}, ... }

  // Clear appropriate section(s) first
  if (dataType === 'all') {
    clearAllData()
  } else if (dataType === 'facilityApparatus') {
    experimentData.value.facility = {}
    experimentData.value.apparatus = {}
  } else if (dataType === 'daq') {
    experimentData.value.daq = {}
  } else if (dataType === 'sample') {
    experimentData.value.sample = {}
  } else if (dataType === 'experiment' || dataType === 'protocol') {
    experimentData.value.experiment = {}
  } else if (dataType === 'data') {
    experimentData.value.data = {}
  }

  // Load the data based on dataType
  if (dataType === 'facilityApparatus' || dataType === 'all') {
    if (lapsData.facility) experimentData.value.facility = lapsData.facility
    if (lapsData.apparatus) experimentData.value.apparatus = lapsData.apparatus
  }
  if (dataType === 'daq' || dataType === 'all') {
    if (lapsData.daq) experimentData.value.daq = lapsData.daq
  }
  if (dataType === 'sample' || dataType === 'all') {
    if (lapsData.sample) experimentData.value.sample = lapsData.sample
  }
  if (dataType === 'experiment' || dataType === 'protocol' || dataType === 'all') {
    if (lapsData.experiment) experimentData.value.experiment = lapsData.experiment
  }
  if (dataType === 'data' || dataType === 'all') {
    if (lapsData.data) experimentData.value.data = lapsData.data
  }

  // Load experiment ID if loading all data
  if (dataType === 'all' || dataType === 'experiment') {
    // Try multiple locations for experiment_id
    if (inData.experiment_id) {
      experimentId.value = inData.experiment_id
    } else if (lapsData.experiment?.id) {
      experimentId.value = lapsData.experiment.id
    }
  }
}

// Clear all experiment data
const clearAllData = () => {
  experimentData.value = {
    facility: {},
    apparatus: {},
    daq: {},
    sample: {},
    experiment: {},
    data: {}
  }
  experimentId.value = ''
}

// ===== Section-Level Load Handlers (from LoadDataBar in SectionModal) =====

// Handle "from Previous Experiment" click in section modal
const handleSectionLoadFromPrevious = (section) => {
  chooseExperimentDataType.value = section
  showChooseExperimentModal.value = true
}

// Handle "From JSON File" load in section modal
const handleSectionLoadFromJson = (section, data) => {
  loadExperimentData(data, section)
  // Close and reopen modal to refresh with new data
  const currentSection = activeSection.value
  activeSection.value = null
  setTimeout(() => {
    activeSection.value = currentSection
  }, 50)
}

// Handle "Clear Interface" click in section modal
const handleSectionClear = (section) => {
  if (section === 'facilityApparatus') {
    experimentData.value.facility = {}
    experimentData.value.apparatus = {}
  } else if (section === 'protocol') {
    if (experimentData.value.experiment) {
      experimentData.value.experiment.protocol = []
    }
  } else {
    experimentData.value[section] = {}
  }
  // Close and reopen modal to refresh with cleared data
  const currentSection = activeSection.value
  activeSection.value = null
  setTimeout(() => {
    activeSection.value = currentSection
  }, 50)
}

// Expose methods for SectionModal to use for per-section loading
const openChooseExperimentForSection = (dataType) => {
  chooseExperimentDataType.value = dataType
  showChooseExperimentModal.value = true
}

const openChooseApparatusModal = () => {
  showChooseApparatusModal.value = true
}

// Expose to SectionModal via provide/inject or props
defineExpose({
  openChooseExperimentForSection,
  openChooseApparatusModal,
  loadExperimentData
})
</script>

<style scoped>
.download-btn {
  background-color: var(--strabo-bg-tertiary, #374151);
  border: 1px solid var(--strabo-border, #4b5563);
  border-radius: 0.375rem;
  padding: 0.5rem;
  color: var(--strabo-text-secondary);
  cursor: pointer;
  transition: all 0.2s;
}

.download-btn:hover {
  background-color: var(--strabo-bg-secondary);
  color: var(--strabo-text-primary);
}

.collab-note {
  background-color: var(--strabo-bg-secondary, #2d2d2d);
  border: 1px solid var(--strabo-border, #424242);
  border-left: 4px solid #60a5fa;
  border-radius: 0.375rem;
  padding: 0.75rem 1rem;
  margin-bottom: 0.5rem;
  line-height: 1.5;
}

.collab-warn {
  border-left-color: #f59e0b;
}

.page-title {
  font-size: 1.75rem;
  font-weight: 600;
  color: var(--strabo-text-primary);
  margin-bottom: 0.25rem;
}

.page-subtitle {
  font-size: 1rem;
  color: var(--strabo-text-secondary);
}

.form-section {
  background-color: var(--strabo-bg-secondary);
  border: 1px solid var(--strabo-border);
  border-radius: 0.5rem;
  padding: 1rem;
}

.form-label {
  display: block;
  font-weight: 600;
  margin-bottom: 0.5rem;
  color: var(--strabo-text-primary);
}
</style>
