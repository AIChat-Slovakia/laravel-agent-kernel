<script setup>
import { useAttrs } from 'vue'
import { cn } from '@/lib/utils'
defineOptions({ inheritAttrs: false })
const attrs = useAttrs()
</script>

<template>
    <div :class="cn('flex flex-col-reverse gap-2 sm:flex-row sm:justify-end', attrs.class)">
        <slot />
    </div>
</template>
