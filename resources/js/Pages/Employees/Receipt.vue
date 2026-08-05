<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { ArrowLeft, CheckCircle, AlertCircle, ExternalLink, Lock } from 'lucide-vue-next';

const props = defineProps({
    employee: { type: Object, required: true },
    receipt: { type: Object, required: true },
});

const isSuccess = computed(() => {
    const code = props.receipt.status_code;
    return code !== null && code >= 200 && code < 300;
});

const wasTruncated = computed(() => {
    return props.receipt.response_body && props.receipt.response_body._truncated === true;
});

const requestJson = computed(() => prettyJson(props.receipt.request_params));
const responseJson = computed(() => prettyJson(props.receipt.response_body));

function prettyJson(value) {
    if (value === null || value === undefined) return '-';
    try {
        return JSON.stringify(value, null, 2);
    } catch (e) {
        return String(value);
    }
}

// "Verify in the source platform" deep link - built best-effort for the
// integrations where it's straightforward. Falls back to nothing.
const verifyLink = computed(() => {
    const tool = props.receipt.tool;
    const action = props.receipt.action;

    if (tool === 'ga4') {
        const propertyId = props.receipt.request_params?.property_id;
        if (propertyId) {
            return {
                label: 'Open this property in Google Analytics',
                url: `https://analytics.google.com/analytics/web/#/p${propertyId}/reports/intelligenthome`,
            };
        }
    }

    if (tool === 'meta-ads') {
        return {
            label: 'Open Meta Ads Manager',
            url: 'https://business.facebook.com/adsmanager',
        };
    }

    if (tool === 'shopify') {
        return {
            label: 'Open your Shopify admin',
            url: 'https://admin.shopify.com',
        };
    }

    if (tool === 'google-ads') {
        return {
            label: 'Open Google Ads',
            url: 'https://ads.google.com',
        };
    }

    if (tool === 'gsc') {
        return {
            label: 'Open Google Search Console',
            url: 'https://search.google.com/search-console',
        };
    }

    return null;
});

const showFullResponse = ref(false);
const responseLineCount = computed(() => (responseJson.value.match(/\n/g) || []).length + 1);
const responsePreview = computed(() => {
    if (showFullResponse.value || responseLineCount.value <= 50) return responseJson.value;
    return responseJson.value.split('\n').slice(0, 50).join('\n');
});
</script>

<template>
    <Head :title="`Receipt · ${receipt.tool}.${receipt.action}`" />

    <AuthenticatedLayout>
        <div class="p-6 sm:p-8">
        <div>

            <!-- Header card -->
            <div class="dash-card p-6 mb-4">
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <div class="dash-eyebrow mb-1">
                            Tool call receipt
                        </div>
                        <h1 class="dash-h2">
                            {{ receipt.tool }} · {{ receipt.action }}
                        </h1>
                        <div class="dash-sub mt-2">
                            {{ receipt.created_at_human }}
                            <span class="mx-1">·</span>
                            <span class="font-['JetBrains_Mono'] text-xs">{{ receipt.created_at }}</span>
                        </div>
                    </div>

                    <div class="flex flex-col items-end gap-2">
                        <span class="dash-pill">
                            <CheckCircle v-if="isSuccess" class="w-3.5 h-3.5" :style="{ color: '#16a34a' }" />
                            <AlertCircle v-else class="w-3.5 h-3.5" :style="{ color: '#dc2626' }" />
                            HTTP {{ receipt.status_code ?? '-' }}
                        </span>
                        <div v-if="receipt.duration_ms !== null" class="text-xs text-[#888] font-['JetBrains_Mono']">
                            {{ receipt.duration_ms }}ms
                        </div>
                    </div>
                </div>

                <div v-if="receipt.error_message" class="mt-4 px-3 py-2 bg-red-50 border border-red-200 text-sm text-red-700">
                    {{ receipt.error_message }}
                </div>
            </div>

            <!-- Request -->
            <div class="dash-card p-6 mb-4">
                <h2 class="dash-label">
                    What the agent asked
                </h2>
                <div class="text-sm mb-3">
                    <span class="font-['JetBrains_Mono'] text-xs px-2 py-0.5 border border-black bg-[#f6f6f6]">{{ receipt.method }}</span>
                    <span class="ml-2 font-['JetBrains_Mono'] text-xs text-[#888] break-all">{{ receipt.target_url || '-' }}</span>
                </div>
                <pre class="font-['JetBrains_Mono'] text-xs text-black bg-[#f6f6f6] border border-black p-4 overflow-x-auto whitespace-pre-wrap">{{ requestJson }}</pre>
            </div>

            <!-- Response -->
            <div class="dash-card p-6 mb-4">
                <div class="flex items-center justify-between mb-3">
                    <h2 class="dash-label" style="margin-bottom:0;">
                        What the API returned
                    </h2>
                    <span v-if="receipt.response_size !== null" class="text-xs text-[#888] font-['JetBrains_Mono']">
                        {{ receipt.response_size }} bytes
                    </span>
                </div>

                <div v-if="wasTruncated" class="mb-3 px-3 py-2 bg-amber-50 border border-amber-200 text-xs text-amber-700">
                    Response body was truncated before storage to keep audit logs lean.
                    The agent saw the full payload - this page shows only the truncation marker.
                </div>

                <pre class="font-['JetBrains_Mono'] text-xs text-black bg-[#f6f6f6] border border-black p-4 overflow-x-auto whitespace-pre-wrap">{{ responsePreview }}</pre>

                <button
                    v-if="responseLineCount > 50 && !showFullResponse"
                    type="button"
                    class="mt-2 text-xs text-[#888] hover:text-black underline font-['JetBrains_Mono']"
                    @click="showFullResponse = true"
                >
                    Show all {{ responseLineCount }} lines
                </button>
            </div>

            <!-- Verify externally -->
            <div v-if="verifyLink" class="dash-card p-6 mb-4">
                <h2 class="dash-label">
                    Verify independently
                </h2>
                <a
                    :href="verifyLink.url"
                    target="_blank"
                    rel="noopener"
                    class="dash-btn dash-btn--ghost dash-btn--sm"
                >
                    {{ verifyLink.label }}
                    <ExternalLink class="w-3.5 h-3.5" />
                </a>
            </div>

            <!-- Privacy note -->
            <div class="flex items-start gap-2 dash-sub px-2 py-2">
                <Lock class="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                <span>
                    Only you and your agent saw this call. Tokens and credentials are scrubbed before display.
                </span>
            </div>
        </div>
        </div>
    </AuthenticatedLayout>
</template>
