<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { ref, onMounted, onUnmounted, onErrorCaptured } from 'vue';
import { ArrowLeft, FileText, Save, Loader2, Check, AlertCircle } from 'lucide-vue-next';
import { csrfHeaders } from '@/lib/csrf';

const props = defineProps({
    employee: Object,
    files: Array,
    descriptions: Object,
});

const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform ?? '');

// Debug: log props on component setup
console.log('[Brain] Component setup, props:', { 
    employee: props.employee?.id, 
    filesCount: props.files?.length,
    employeeName: props.employee?.name 
});

// Error boundary
const renderError = ref(null);
onErrorCaptured((err, instance, info) => {
    console.error('[Brain] Vue error captured:', err, info);
    renderError.value = err.message;
    return false; // prevent propagation
});

const selectedFile = ref(null);
const content = ref('');
const loading = ref(false);
const saving = ref(false);
const saved = ref(false);
const dirty = ref(false);
const saveError = ref(false);
const lastSaved = ref(null);

async function selectFile(file) {
    if (loading.value) return;
    if (dirty.value && selectedFile.value && selectedFile.value.name !== file.name) {
        // Auto-save current file before switching
        await saveFile(true);
    }

    selectedFile.value = file;
    loading.value = true;
    content.value = '';
    dirty.value = false;
    saved.value = false;
    saveError.value = false;

    try {
        const res = await fetch(route('employees.brain.file', [props.employee.id, file.name]), {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (res.ok) {
            const data = await res.json();
            content.value = data.content ?? '';
        } else {
            content.value = '';
        }
    } catch {
        content.value = '';
    } finally {
        loading.value = false;
    }
}

async function saveFile(silent = false) {
    if (!selectedFile.value || saving.value || !dirty.value) return;

    saving.value = true;
    saved.value = false;
    saveError.value = false;

    try {
        const res = await fetch(route('employees.brain.update', [props.employee.id, selectedFile.value.name]), {
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                ...csrfHeaders(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ content: content.value }),
        });

        if (res.ok) {
            saved.value = true;
            dirty.value = false;
            lastSaved.value = new Date();
            if (!silent) {
                setTimeout(() => { saved.value = false; }, 3000);
            }
        } else {
            if (!silent) saveError.value = true;
        }
    } catch {
        if (!silent) saveError.value = true;
    } finally {
        saving.value = false;
    }
}

function onInput() {
    dirty.value = true;
    saved.value = false;
    saveError.value = false;
}

function handleKeydown(e) {
    if ((e.metaKey || e.ctrlKey) && e.key === 's') {
        e.preventDefault();
        saveFile();
    }
}

function formatTime(date) {
    if (!date) return '';
    return date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
}

onMounted(() => {
    window.addEventListener('keydown', handleKeydown);
    if (props.files?.length) {
        selectFile(props.files[0]);
    }
});

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeydown);
});
</script>

<template>
    <Head :title="`${employee?.name ?? 'Employee'} - Brain`" />

    <AuthenticatedLayout>
        <div class="p-6 sm:p-8">
        <!-- Error boundary fallback -->
        <div v-if="renderError" class="dash-card p-6">
            <h2 class="dash-h2 text-red-600">Render Error</h2>
            <p class="dash-sub mt-2">{{ renderError }}</p>
            <p class="dash-sub mt-2">Check browser console for details.</p>
        </div>

        <template v-else-if="!employee">
            <div class="dash-card p-6">
                <p class="dash-sub">Employee data not available. <a :href="route('employees.index')" class="underline text-black">Return to employees</a></p>
            </div>
        </template>

        <template v-else>

        <!-- Two-column editor layout -->
        <div class="dash-card flex gap-0 min-h-[calc(100vh-200px)] overflow-hidden">

            <!-- Left sidebar: file list -->
            <div class="w-52 shrink-0 bg-white flex flex-col" style="border-right:1px solid #000;">
                <div class="px-4 py-3" style="border-bottom:1px solid #000;">
                    <h3 class="dash-label" style="margin-bottom:0;">Brain Files</h3>
                </div>
                <nav class="flex-1 py-0 overflow-y-auto">
                    <button
                        v-for="file in files"
                        :key="file.name"
                        @click="selectFile(file)"
                        :class="[
                            'w-full text-left px-4 py-2.5 transition-colors duration-100 block',
                            selectedFile?.name === file.name
                                ? 'bg-black text-white'
                                : 'text-[#555] hover:bg-[#f4f4f4] hover:text-[#111]',
                        ]"
                        style="border-bottom:1px solid #000;"
                    >
                        <div class="flex items-center gap-2">
                            <FileText :class="['h-3.5 w-3.5 shrink-0', selectedFile?.name === file.name ? 'text-white' : 'text-[#888]']" />
                            <span class="text-[13px] font-semibold truncate font-['JetBrains_Mono']">{{ file.name }}</span>
                        </div>
                        <p :class="['text-[11px] mt-0.5 pl-5.5 truncate', selectedFile?.name === file.name ? 'text-[#bbb]' : 'text-[#999]']">
                            {{ file.description }}
                        </p>
                    </button>
                </nav>
            </div>

            <!-- Right panel: editor -->
            <div class="flex-1 flex flex-col bg-white min-w-0">

                <!-- Top bar -->
                <div class="flex items-center justify-between px-5 py-2.5" style="border-bottom:1px solid #000;">
                    <span class="text-[13px] font-['JetBrains_Mono'] text-[#111]">{{ selectedFile?.name || 'Select a file' }}</span>

                    <div class="flex items-center gap-3">
                        <!-- Status indicators -->
                        <span v-if="saveError" class="dash-pill" style="color:#dc2626;">
                            <AlertCircle class="h-3 w-3" /> Save failed
                        </span>
                        <span v-else-if="saving" class="dash-pill">Saving…</span>
                        <span v-else-if="saved" class="dash-pill" style="color:#16a34a;">
                            ✓ Saved{{ lastSaved ? ' at ' + formatTime(lastSaved) : '' }}
                        </span>
                        <span v-else-if="dirty" class="dash-pill">
                            <span class="dash-dot" style="background:#fb923c;"></span>
                            Unsaved changes
                        </span>

                        <!-- Save button -->
                        <button
                            v-if="selectedFile"
                            @click="saveFile()"
                            :disabled="saving || !dirty"
                            class="dash-btn dash-btn--solid dash-btn--sm"
                        >
                            <Loader2 v-if="saving" class="h-3.5 w-3.5 animate-spin" />
                            <Check v-else-if="saved" class="h-3.5 w-3.5" />
                            <Save v-else class="h-3.5 w-3.5" />
                            {{ saving ? 'Saving…' : 'Save' }}
                        </button>
                    </div>
                </div>

                <!-- Loading -->
                <div v-if="loading" class="flex-1 flex items-center justify-center">
                    <Loader2 class="h-6 w-6 animate-spin text-[#888]" />
                </div>

                <!-- No selection -->
                <div v-else-if="!selectedFile" class="flex-1 flex items-center justify-center">
                    <p class="dash-sub">Select a file from the sidebar</p>
                </div>

                <!-- Textarea -->
                <textarea
                    v-else
                    v-model="content"
                    @input="onInput"
                    spellcheck="false"
                    autocomplete="off"
                    class="dash-textarea flex-1 w-full resize-none border-0 focus:shadow-none"
                    :placeholder="`# ${selectedFile.name}\n\nStart typing…`"
                />

                <!-- Footer hint -->
                <div class="px-5 py-1.5 flex items-center justify-between" style="border-top:1px solid #000;">
                    <span class="text-[10px] text-[#888] font-['JetBrains_Mono']">{{ selectedFile?.description || '' }}</span>
                    <span class="text-[10px] text-[#888] font-['JetBrains_Mono']">{{ isMac ? '⌘S' : 'Ctrl+S' }} to save</span>
                </div>
            </div>
        </div>
        </template>
        </div>
    </AuthenticatedLayout>
</template>
