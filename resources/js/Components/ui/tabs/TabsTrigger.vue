<script setup>
import { TabsTrigger } from 'radix-vue'
import { useAttrs } from 'vue'
import { cn } from '@/lib/utils'
defineOptions({ inheritAttrs: false })
const props = defineProps({ value: { type: [String, Number], required: true } })
const attrs = useAttrs()
</script>

<template>
    <TabsTrigger
        :value="props.value"
        v-bind="attrs"
        :class="cn(
            'inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50 data-[state=active]:bg-card data-[state=active]:text-foreground data-[state=active]:shadow-sm',
            attrs.class,
        )"
    >
        <slot />
    </TabsTrigger>
</template>
