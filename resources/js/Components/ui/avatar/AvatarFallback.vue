<script setup>
import { AvatarFallback } from 'radix-vue'
import { useAttrs } from 'vue'
import { cn } from '@/lib/utils'
defineOptions({ inheritAttrs: false })
const attrs = useAttrs()
</script>

<template>
    <AvatarFallback
        v-bind="attrs"
        :class="cn('flex h-full w-full items-center justify-center rounded-full bg-muted text-sm font-medium text-muted-foreground', attrs.class)"
    >
        <slot />
    </AvatarFallback>
</template>
