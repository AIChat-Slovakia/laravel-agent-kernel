<script setup lang="ts">
/**
 * A platform's real brand mark, for option rows that name a platform (posting
 * channels, ad platforms, review sources, signup attribution).
 *
 * Renders nothing when we ship no mark for the id, so a caller can hand it any
 * answer text without guarding first - the row simply has no logo. See
 * lib/platformLogos for the file map and the matcher.
 */
import { computed } from 'vue';
import { platformLogoSrc, logoIdFor } from '@/lib/platformLogos';

const props = withDefaults(
    defineProps<{
        /** A platform id, or any text that names one ("@brand · Instagram"). */
        id?: string | null;
        size?: number;
    }>(),
    { id: null, size: 20 },
);

const src = computed(() => platformLogoSrc(props.id) ?? platformLogoSrc(logoIdFor(props.id)));
</script>

<template>
    <img
        v-if="src"
        :src="src"
        alt=""
        aria-hidden="true"
        :width="size"
        :height="size"
        class="shrink-0 object-contain"
        :style="{ width: `${size}px`, height: `${size}px` }"
    />
</template>
