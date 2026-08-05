<script setup>
import { ref, computed, nextTick, onMounted, watch } from 'vue';
import { Loader2, Paperclip, X, FileText, ArrowUp, Square, Link2 } from 'lucide-vue-next';

const props = defineProps({
    modelValue: { type: String, default: '' },
    suspended: { type: Boolean, default: false },
    sending: { type: Boolean, default: false },
    error: { type: String, default: '' },
    images: { type: Array, default: () => [] },
    docs: { type: Array, default: () => [] },
    integrations: { type: Array, default: () => [] },
    placeholder: { type: String, default: 'Ask me anything...' },
    autofocus: { type: Boolean, default: false },
    // Visible chip for silently-attached card context handed over by a pre-fill
    // action (ENG-559): tells the user the agent will see the referenced item.
    contextLabel: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue', 'send', 'stop', 'add-files', 'remove-image', 'remove-doc', 'paste', 'open-connectors', 'clear-context']);

const composer = ref(null);
const fileInput = ref(null);

function autoGrow() {
    const el = composer.value;
    if (!el) return;
    el.style.height = 'auto';
    el.style.height = Math.min(el.scrollHeight, 160) + 'px';
}
function onInput(e) { emit('update:modelValue', e.target.value); nextTick(autoGrow); }
function pickFiles() { fileInput.value?.click(); }
function onFilesChosen(e) { emit('add-files', e.target.files); e.target.value = ''; }

const hasContent = computed(() => !!(props.modelValue.trim() || props.images.length || props.docs.length));

// Keep the textarea height in sync when the draft is set programmatically
// (e.g. a suggestion tile prefilling it before send).
watch(() => props.modelValue, () => nextTick(autoGrow));
onMounted(() => { autoGrow(); if (props.autofocus && composer.value) composer.value.focus(); });
</script>

<template>
    <div class="raya-composer">
        <p v-if="error" class="raya-error">{{ error }}</p>

        <!-- Attached card context (from a pre-fill action) - visible so the user
             knows the agent will see the referenced item, dismissible if not. -->
        <div v-if="contextLabel" class="raya-context" :title="contextLabel">
            <Link2 class="h-3.5 w-3.5 shrink-0" />
            <span class="raya-context-label">{{ contextLabel }}</span>
            <button type="button" aria-label="Remove attached context" @click="emit('clear-context')">
                <X class="h-3 w-3" />
            </button>
        </div>

        <div v-if="images.length || docs.length" class="raya-attachments">
            <div v-for="(a, i) in images" :key="'i' + i" class="raya-att">
                <img :src="a.url" :alt="a.name" />
                <button type="button" aria-label="Remove" @click="emit('remove-image', i)"><X class="h-3 w-3" /></button>
            </div>
            <div v-for="(d, i) in docs" :key="'d' + i" class="raya-att raya-att--doc">
                <Loader2 v-if="d.uploading" class="h-3.5 w-3.5 animate-spin" />
                <FileText v-else class="h-3.5 w-3.5" />
                <span>{{ d.name }}</span>
                <button type="button" aria-label="Remove" @click="emit('remove-doc', i)"><X class="h-3 w-3" /></button>
            </div>
        </div>

        <textarea
            ref="composer" :value="modelValue" rows="1" :disabled="suspended"
            :placeholder="suspended ? 'Agent paused - top up credits to chat' : placeholder"
            class="raya-input" @input="onInput" @paste="emit('paste', $event)" @keydown.enter.exact.prevent="emit('send')"
        ></textarea>

        <div class="raya-composer-foot">
            <div class="raya-tools">
                <input ref="fileInput" type="file" multiple class="hidden" @change="onFilesChosen" />
                <button type="button" class="raya-attach" :disabled="suspended" title="Attach images or files" @click="pickFiles">
                    <Paperclip class="h-[18px] w-[18px]" />
                </button>
                <button
                    v-for="it in integrations" :key="it.provider" type="button"
                    class="raya-int" :title="`${it.label} - manage connectors`"
                    @click="emit('open-connectors')"
                >
                    <img :src="it.logo" :alt="it.label" />
                </button>
            </div>
            <!-- One button, one decision (ENG-833): with something typed it sends —
                 a second ask now queues behind the running turn instead of being
                 refused, so Send has to stay reachable while `sending`. With the
                 composer empty there is nothing to send, so it stops the run. -->
            <button v-if="sending && !hasContent" type="button" class="raya-send raya-send--stop" title="Stop" @click="emit('stop')">
                <Square class="h-4 w-4" />
            </button>
            <button v-else type="button" class="raya-send" :class="{ 'raya-send--ready': hasContent }"
                :disabled="suspended || !hasContent" title="Send" @click="emit('send')">
                <ArrowUp class="h-[18px] w-[18px]" />
            </button>
        </div>
    </div>
</template>

<style scoped>
.raya-composer {
    background: #fff;
    border: 1px solid #ececec;
    border-radius: 20px;
    box-shadow: 0 6px 24px rgba(0, 0, 0, 0.06), 0 1px 2px rgba(0, 0, 0, 0.04);
    padding: 13px 16px 10px;
}
.raya-error { margin: 0 0 8px; font-size: 13px; color: #d24; }
.raya-context {
    display: inline-flex; align-items: center; gap: 6px; max-width: 100%;
    margin-bottom: 10px; padding: 5px 8px 5px 10px;
    background: #f4f4f5; border: 1px solid #e4e4e7; border-radius: 999px;
    font-size: 12px; color: #52525b;
}
.raya-context-label { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.raya-context button {
    display: inline-flex; flex-shrink: 0; padding: 2px; margin-left: 2px;
    color: #71717a; background: none; border: 0; border-radius: 999px; cursor: pointer;
}
.raya-context button:hover { color: #18181b; background: #e4e4e7; }
.raya-attachments { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 10px; }
.raya-att { position: relative; }
.raya-att img { height: 52px; width: 52px; object-fit: cover; border-radius: 10px; border: 1px solid #eaeaea; }
.raya-att--doc { display: inline-flex; align-items: center; gap: 6px; height: 52px; padding: 0 12px; border: 1px solid #eaeaea; border-radius: 10px; font-size: 12px; background: #fafafa; }
.raya-att--doc span { max-width: 130px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.raya-att button { position: absolute; top: -6px; right: -6px; background: #1a1a1a; color: #fff; border: 0; border-radius: 999px; padding: 3px; display: inline-flex; cursor: pointer; }

.raya-input {
    width: 100%; border: 0; outline: none; resize: none; background: transparent;
    font-family: inherit; font-size: 14.5px; line-height: 1.5; color: #1a1a1a;
    max-height: 160px; padding: 2px 4px 0;
}
.raya-input::placeholder { color: #b0b0b0; }
.raya-input:disabled { opacity: 0.5; }
/* Neutralize the @tailwindcss/forms focus ring on the textarea. */
.raya-input:focus, .raya-input:focus-visible { outline: none; box-shadow: none; border-color: transparent; }

.raya-composer-foot { display: flex; align-items: center; gap: 8px; margin-top: 10px; }
.raya-tools { display: flex; align-items: center; gap: 8px; flex: 1; }
.raya-attach { display: inline-flex; padding: 4px; color: #6f6f6f; background: none; border: 0; cursor: pointer; }
.raya-attach:hover { color: #1a1a1a; }
.raya-attach:disabled { opacity: 0.4; cursor: not-allowed; }
.raya-int { display: inline-flex; align-items: center; justify-content: center; height: 26px; width: 26px; padding: 0; border-radius: 999px; border: 1px solid #ececec; background: #fff; cursor: pointer; transition: border-color 0.15s, transform 0.1s; }
.raya-int:hover { border-color: #cbcbcb; transform: translateY(-1px); }
.raya-int img { height: 14px; width: 14px; object-fit: contain; }

.raya-send {
    display: inline-flex; align-items: center; justify-content: center;
    height: 34px; width: 34px; flex-shrink: 0;
    border-radius: 999px; border: 0; cursor: pointer;
    background: #d7d7d7; color: #fff; transition: background-color 0.15s, transform 0.1s;
}
.raya-send:disabled { cursor: default; }
.raya-send--ready { background: #1a1a1a; }
.raya-send--ready:hover { transform: translateY(-1px); }
.raya-send--stop { background: #1a1a1a; }

.hidden { display: none; }
@keyframes spin { to { transform: rotate(360deg); } }
.animate-spin { animation: spin 0.9s linear infinite; }
</style>
