<script setup>
import { DialogTitle, useForwardProps } from 'radix-vue'
import { computed, useAttrs } from 'vue'
import { cn } from '@/lib/utils'
defineOptions({ inheritAttrs: false })
const attrs = useAttrs()
const forwarded = useForwardProps(computed(() => ({})))
</script>

<template>
    <DialogTitle v-bind="{ ...forwarded, ...attrs }" :class="cn('text-lg font-semibold text-foreground', attrs.class)">
        <slot />
    </DialogTitle>
</template>
