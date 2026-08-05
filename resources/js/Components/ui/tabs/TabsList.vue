<script setup>
import { TabsList } from 'radix-vue'
import { useAttrs } from 'vue'
import { cn } from '@/lib/utils'
defineOptions({ inheritAttrs: false })
const attrs = useAttrs()
</script>

<template>
    <TabsList
        v-bind="attrs"
        :class="cn('inline-flex h-10 items-center gap-1 rounded-lg bg-muted p-1 text-muted-foreground', attrs.class)"
    >
        <slot />
    </TabsList>
</template>
