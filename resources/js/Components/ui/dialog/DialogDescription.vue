<script setup>
import { DialogDescription } from 'radix-vue'
import { useAttrs } from 'vue'
import { cn } from '@/lib/utils'
defineOptions({ inheritAttrs: false })
const attrs = useAttrs()
</script>

<template>
    <DialogDescription v-bind="attrs" :class="cn('text-sm text-muted-foreground', attrs.class)">
        <slot />
    </DialogDescription>
</template>
