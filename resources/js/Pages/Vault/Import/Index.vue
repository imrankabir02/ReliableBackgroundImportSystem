<script setup>
import { ref, onMounted, onBeforeUnmount } from 'vue';
import { Head } from '@inertiajs/vue3';
import Layout from '@/Layouts/Layout.vue';
import { 
  Upload, 
  FileText, 
  RefreshCw, 
  CheckCircle, 
  XCircle, 
  AlertTriangle, 
  Ban, 
  Download, 
  Loader2, 
  History,
  Info
} from 'lucide-vue-next';
import axios from 'axios';

const props = defineProps({
  layoutData: Object,
  vault: Object,
});

const jobs = ref([]);
const fileInput = ref(null);
const selectedFile = ref(null);
const uploading = ref(false);
const errorMsg = ref('');
const successMsg = ref('');
const duplicateJob = ref(null);
const pollingInterval = ref(null);
const errorsMap = ref({}); // job_id -> list of error rows

const fetchJobs = async () => {
  try {
    const response = await axios.get('/api/import');
    jobs.value = response.data.data;
    checkAndStartPolling();
  } catch (err) {
    console.error('Failed to fetch import jobs', err);
  }
};

const triggerFileInput = () => {
  fileInput.value.click();
};

const handleFileChange = (event) => {
  const file = event.target.files[0];
  if (file) {
    selectedFile.value = file;
    errorMsg.value = '';
    successMsg.value = '';
    duplicateJob.value = null;
  }
};

const uploadFile = async () => {
  if (!selectedFile.value) {
    errorMsg.value = 'Please select a CSV or vCard file first.';
    return;
  }

  uploading.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  duplicateJob.value = null;

  const formData = new FormData();
  formData.append('file', selectedFile.value);
  formData.append('vault_id', props.vault.id);

  try {
    const response = await axios.post('/api/import', formData, {
      headers: {
        'Content-Type': 'multipart/form-data',
      },
    });

    successMsg.value = `Import file "${selectedFile.value.name}" has been uploaded successfully! Processing started in the background.`;
    selectedFile.value = null;
    if (fileInput.value) fileInput.value.value = '';
    
    // Refresh jobs immediately
    await fetchJobs();
  } catch (err) {
    if (err.response && err.response.status === 409) {
      duplicateJob.value = err.response.data;
      errorMsg.value = 'This file has already been uploaded and processed recently. See duplicate details below.';
    } else {
      errorMsg.value = err.response?.data?.error || err.response?.data?.message || 'An error occurred during file upload. Please try again.';
    }
  } finally {
    uploading.value = false;
  }
};

const cancelJob = async (jobId) => {
  if (!confirm('Are you sure you want to cancel this import job?')) {
    return;
  }
  try {
    await axios.post(`/api/import/${jobId}/cancel`);
    await fetchJobs();
  } catch (err) {
    alert(err.response?.data?.error || 'Failed to cancel the import job.');
  }
};

const downloadErrorCsv = (jobId) => {
  window.location.href = `/api/import/${jobId}/errors.csv`;
};

const toggleErrorLog = async (jobId) => {
  if (errorsMap.value[jobId]) {
    delete errorsMap.value[jobId];
    errorsMap.value = { ...errorsMap.value };
    return;
  }

  try {
    const response = await axios.get(`/api/import/${jobId}/errors`);
    errorsMap.value = {
      ...errorsMap.value,
      [jobId]: response.data.data
    };
  } catch (err) {
    console.error('Failed to load job errors', err);
  }
};

const getStatusBadgeClass = (status) => {
  switch (status) {
    case 'pending': return 'bg-yellow-100 text-yellow-800 dark:bg-yellow-900/30 dark:text-yellow-300';
    case 'processing': return 'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-300';
    case 'completed': return 'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-300';
    case 'failed': return 'bg-red-100 text-red-800 dark:bg-red-900/30 dark:text-red-300';
    case 'cancelled': return 'bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-300';
    default: return 'bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-300';
  }
};

const pollActiveJobs = async () => {
  const activeJobs = jobs.value.filter(j => j.status === 'pending' || j.status === 'processing');
  if (activeJobs.length === 0) {
    stopPolling();
    return;
  }

  for (const job of activeJobs) {
    try {
      const res = await axios.get(`/api/import/${job.id}`);
      const updatedData = res.data.data;
      
      const index = jobs.value.findIndex(j => j.id === job.id);
      if (index !== -1) {
        jobs.value[index] = {
          ...jobs.value[index],
          status: updatedData.status,
          total_rows: updatedData.total_rows,
          processed_rows: updatedData.processed_rows,
          failed_rows: updatedData.failed_rows,
          progress_pct: updatedData.progress_pct,
          estimated_remaining_sec: updatedData.estimated_remaining_sec,
        };
      }
    } catch (err) {
      console.error(`Error polling status for job ${job.id}`, err);
    }
  }

  // Check if any job completed during polling
  const stillActive = jobs.value.some(j => j.status === 'pending' || j.status === 'processing');
  if (!stillActive) {
    stopPolling();
    // Do one final full fetch to refresh all states/times
    fetchJobs();
  }
};

const checkAndStartPolling = () => {
  const hasActive = jobs.value.some(j => j.status === 'pending' || j.status === 'processing');
  if (hasActive && !pollingInterval.value) {
    pollingInterval.value = setInterval(pollActiveJobs, 2000);
  }
};

const stopPolling = () => {
  if (pollingInterval.value) {
    clearInterval(pollingInterval.value);
    pollingInterval.value = null;
  }
};

onMounted(() => {
  fetchJobs();
});

onBeforeUnmount(() => {
  stopPolling();
});
</script>

<template>
  <Layout :title="'Import Contacts - ' + vault.name" :inside-vault="true" :layout-data="layoutData">
    <main class="relative sm:mt-24">
      <div class="max-w-4xl mx-auto py-6 px-4 sm:px-6 lg:px-8">
        <!-- Page Title & Header -->
        <div class="mb-8">
          <h1 class="text-3xl font-extrabold text-gray-900 dark:text-white">Import Contacts</h1>
          <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
            Upload CSV or vCard (.vcf) files to bulk import contacts into <span class="font-semibold text-gray-800 dark:text-gray-200">{{ vault.name }}</span>. The import is processed in the background so you can continue using Monica CRM.
          </p>
        </div>

        <!-- Success & Error Messages -->
        <div v-if="successMsg" class="mb-6 p-4 rounded-lg bg-green-50 border border-green-200 text-green-700 flex items-start dark:bg-green-950/20 dark:border-green-900/50 dark:text-green-300">
          <CheckCircle class="h-5 w-5 mr-3 shrink-0 mt-0.5" />
          <div>{{ successMsg }}</div>
        </div>

        <div v-if="errorMsg" class="mb-6 p-4 rounded-lg bg-red-50 border border-red-200 text-red-700 flex items-start dark:bg-red-950/20 dark:border-red-900/50 dark:text-red-300">
          <AlertTriangle class="h-5 w-5 mr-3 shrink-0 mt-0.5" />
          <div class="flex-grow">
            <div>{{ errorMsg }}</div>
            
            <!-- Duplicate job details -->
            <div v-if="duplicateJob" class="mt-3 p-3 bg-white/50 rounded-md border border-red-100 text-xs dark:bg-black/20 dark:border-red-950">
              <p class="font-semibold">Duplicate Job Information:</p>
              <ul class="list-disc list-inside mt-1 space-y-1">
                <li>Job ID: <span class="font-mono">{{ duplicateJob.job_id }}</span></li>
                <li>Status: <span class="capitalize">{{ duplicateJob.status }}</span></li>
              </ul>
              <button 
                @click="router.visit(`/vaults/${vault.id}/import`)"
                class="mt-2 text-red-800 font-semibold underline hover:text-red-900 dark:text-red-400 dark:hover:text-red-300">
                Refresh Dashboard
              </button>
            </div>
          </div>
        </div>

        <!-- Upload Form Container -->
        <div class="bg-white border border-gray-200 rounded-xl p-6 shadow-sm dark:bg-gray-900 dark:border-gray-800 mb-8">
          <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4 flex items-center">
            <Upload class="h-5 w-5 mr-2 text-indigo-500" />
            Upload New Import File
          </h2>

          <div 
            @click="triggerFileInput"
            class="border-2 border-dashed border-gray-300 rounded-xl p-8 text-center cursor-pointer hover:border-indigo-500 hover:bg-gray-50/50 dark:border-gray-700 dark:hover:border-indigo-400 dark:hover:bg-slate-900/50 transition-all duration-200">
            <input 
              type="file" 
              ref="fileInput" 
              class="hidden" 
              accept=".csv,.vcf" 
              @change="handleFileChange" 
            />
            
            <div v-if="!selectedFile" class="flex flex-col items-center">
              <FileText class="h-12 w-12 text-gray-400 mb-3" />
              <p class="text-sm font-medium text-gray-700 dark:text-gray-300">
                Drag & drop or <span class="text-indigo-600 dark:text-indigo-400 hover:underline">browse files</span>
              </p>
              <p class="text-xs text-gray-500 mt-1">Supports CSV or vCard (.vcf) formats</p>
            </div>
            
            <div v-else class="flex flex-col items-center">
              <FileText class="h-12 w-12 text-indigo-500 mb-3" />
              <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ selectedFile.name }}</p>
              <p class="text-xs text-gray-500 mt-1">{{ (selectedFile.size / 1024).toFixed(2) }} KB</p>
              <button 
                @click.stop="selectedFile = null" 
                class="mt-3 text-xs text-red-600 hover:text-red-800 dark:text-red-400 dark:hover:text-red-300 font-medium">
                Remove file
              </button>
            </div>
          </div>

          <div class="mt-6 flex justify-end">
            <button 
              @click="uploadFile"
              :disabled="!selectedFile || uploading"
              class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-lg shadow-sm text-white bg-indigo-600 hover:bg-indigo-700 focus:outline-hidden focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 disabled:opacity-50 disabled:cursor-not-allowed transition duration-150">
              <Loader2 v-if="uploading" class="animate-spin h-4 w-4 mr-2" />
              <Upload v-else class="h-4 w-4 mr-2" />
              {{ uploading ? 'Uploading & Redesigning...' : 'Upload & Start Import' }}
            </button>
          </div>
        </div>

        <!-- Jobs History Section -->
        <div class="bg-white border border-gray-200 rounded-xl p-6 shadow-sm dark:bg-gray-900 dark:border-gray-800">
          <div class="flex items-center justify-between mb-6">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white flex items-center">
              <History class="h-5 w-5 mr-2 text-indigo-500" />
              Import Jobs Log
            </h2>
            <button 
              @click="fetchJobs" 
              class="text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
              <RefreshCw class="h-4 w-4" />
            </button>
          </div>

          <div v-if="jobs.length === 0" class="text-center py-12">
            <History class="h-10 w-10 text-gray-300 dark:text-gray-700 mx-auto mb-3" />
            <p class="text-sm text-gray-500">No import history found in this vault.</p>
          </div>

          <div v-else class="space-y-6">
            <div 
              v-for="job in jobs" 
              :key="job.id" 
              class="border border-gray-100 rounded-xl p-5 dark:border-gray-800 hover:border-gray-200 dark:hover:border-gray-700 transition duration-150">
              
              <!-- Job Header Info -->
              <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
                <div>
                  <h3 class="font-bold text-gray-950 dark:text-white text-base">{{ job.filename }}</h3>
                  <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                    Started: {{ new Date(job.created_at).toLocaleString() }}
                  </p>
                </div>
                <div class="flex items-center gap-2">
                  <span 
                    :class="getStatusBadgeClass(job.status)" 
                    class="px-2.5 py-1 text-xs font-semibold rounded-full uppercase tracking-wider">
                    {{ job.status }}
                  </span>
                </div>
              </div>

              <!-- Progress Bar & Analytics -->
              <div class="space-y-2">
                <div class="flex justify-between text-xs font-medium text-gray-700 dark:text-gray-300">
                  <span>Progress: {{ job.processed_rows }} / {{ job.total_rows }} rows</span>
                  <span v-if="job.status === 'processing' && job.estimated_remaining_sec">
                    Est. Remaining: {{ job.estimated_remaining_sec }}s
                  </span>
                  <span>{{ job.progress_pct || 0 }}%</span>
                </div>

                <div class="w-full bg-gray-100 rounded-full h-3 overflow-hidden dark:bg-gray-800 flex">
                  <!-- Processed rows progress -->
                  <div 
                    class="bg-indigo-600 h-full transition-all duration-300" 
                    :style="{ width: `${job.progress_pct || 0}%` }">
                  </div>
                </div>

                <!-- Numerical Statistics breakdown -->
                <div class="flex flex-wrap gap-4 text-xs mt-3 pt-3 border-t border-gray-100 dark:border-gray-800/50">
                  <div class="text-gray-600 dark:text-gray-400">
                    Processed: <span class="font-bold text-gray-900 dark:text-white">{{ job.processed_rows }}</span>
                  </div>
                  <div class="text-red-600 dark:text-red-400">
                    Failed: <span class="font-bold">{{ job.failed_rows }}</span>
                  </div>
                  <div class="text-gray-600 dark:text-gray-400">
                    Total: <span class="font-bold text-gray-900 dark:text-white">{{ job.total_rows }}</span>
                  </div>
                </div>
              </div>

              <!-- Action buttons for the job -->
              <div class="mt-4 flex flex-wrap gap-2 justify-end">
                <button 
                  v-if="job.status === 'pending' || job.status === 'processing'"
                  @click="cancelJob(job.id)"
                  class="inline-flex items-center px-3 py-1.5 border border-red-300 text-xs font-medium rounded-lg text-red-700 bg-white hover:bg-red-50 focus:outline-hidden dark:border-red-900 dark:text-red-400 dark:bg-gray-950 dark:hover:bg-red-950/20 transition duration-150">
                  <Ban class="h-3.5 w-3.5 mr-1" />
                  Cancel
                </button>

                <button 
                  v-if="job.failed_rows > 0"
                  @click="toggleErrorLog(job.id)"
                  class="inline-flex items-center px-3 py-1.5 border border-gray-300 text-xs font-medium rounded-lg text-gray-700 bg-white hover:bg-gray-50 focus:outline-hidden dark:border-gray-700 dark:text-gray-300 dark:bg-gray-950 dark:hover:bg-gray-800 transition duration-150">
                  <Info class="h-3.5 w-3.5 mr-1" />
                  {{ errorsMap[job.id] ? 'Hide Errors' : 'Show Error Details' }}
                </button>

                <button 
                  v-if="job.failed_rows > 0"
                  @click="downloadErrorCsv(job.id)"
                  class="inline-flex items-center px-3 py-1.5 border border-transparent text-xs font-medium rounded-lg text-white bg-indigo-600 hover:bg-indigo-700 focus:outline-hidden transition duration-150">
                  <Download class="h-3.5 w-3.5 mr-1" />
                  Download Error CSV
                </button>
              </div>

              <!-- Inline Error Details logs panel -->
              <div v-if="errorsMap[job.id]" class="mt-4 p-4 rounded-lg bg-red-50/50 border border-red-100 dark:bg-red-950/10 dark:border-red-950/50 text-xs text-gray-700 dark:text-gray-300">
                <h4 class="font-bold text-red-800 dark:text-red-400 mb-2">Detailed Error Log (First 10)</h4>
                <div class="overflow-x-auto">
                  <table class="min-w-full divide-y divide-red-200 dark:divide-red-950/50">
                    <thead>
                      <tr>
                        <th class="px-2 py-1 text-left font-semibold">Row</th>
                        <th class="px-2 py-1 text-left font-semibold">Message</th>
                        <th class="px-2 py-1 text-left font-semibold">Raw Content</th>
                      </tr>
                    </thead>
                    <tbody class="divide-y divide-red-150 dark:divide-red-950/30">
                      <tr v-for="err in errorsMap[job.id]" :key="err.id">
                        <td class="px-2 py-1 font-mono font-bold">{{ err.row_number }}</td>
                        <td class="px-2 py-1 text-red-650 dark:text-red-400">{{ err.error_message }}</td>
                        <td class="px-2 py-1 font-mono text-[10px] break-all max-w-xs">{{ JSON.stringify(err.raw_data) }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
              </div>

            </div>
          </div>
        </div>

      </div>
    </main>
  </Layout>
</template>
