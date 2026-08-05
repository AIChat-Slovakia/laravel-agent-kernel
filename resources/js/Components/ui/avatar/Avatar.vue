<script setup>
import { AvatarRoot } from 'radix-vue'
import { useAttrs } from 'vue'
import { cn } from '@/lib/utils'
defineOptions({ inheritAttrs: false })
const attrs = useAttrs()
</script>

<template>
    <AvatarRoot
        v-bind="attrs"
        :class="cn('relative flex h-10 w-10 shrink-0 overflow-hidden rounded-full', attrs.class)"
    >
        <slot />
    </AvatarRoot>
</template>
