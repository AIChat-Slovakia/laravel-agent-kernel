<script setup>
import { ToggleGroupItem } from 'radix-vue'
import { useAttrs } from 'vue'
import { cn } from '@/lib/utils'

defineOptions({ inheritAttrs: false })

const props = defineProps({
    value: { type: [String, Number], required: true },
    disabled: { type: Boolean, default: false },
})
const attrs = useAttrs()
</script>

<template>
    <ToggleGroupItem
        :value="props.value"
        :disabled="disabled"
        v-bind="attrs"
        :class="cn(
            'inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md px-2.5 py-1 text-xs font-medium text-muted-foreground transition-all',
            'hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
            'disabled:pointer-events-none disabled:opacity-50',
            'data-[state=on]:bg-primary data-[state=on]:text-primary-foreground data-[state=on]:shadow-sm',
            attrs.class,
        )"
    >
        <slot />
    </ToggleGroupItem>
</template>
