<script setup>
import { useAttrs } from 'vue'
import { cn } from '@/lib/utils'

defineOptions({ inheritAttrs: false })
const attrs = useAttrs()
</script>

<template>
    <div v-bind="{ ...attrs, class: undefined }" :class="cn('rounded-lg border border-border bg-card text-card-foreground shadow-sm', attrs.class)">
        <slot />
    </div>
</template>
