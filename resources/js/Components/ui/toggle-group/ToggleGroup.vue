<script setup>
import { ToggleGroupRoot, useForwardPropsEmits } from 'radix-vue'
import { useAttrs } from 'vue'
import { cn } from '@/lib/utils'

defineOptions({ inheritAttrs: false })

const props = defineProps({
    type: { type: String, default: 'single' },
    modelValue: { type: [String, Number, Array], default: undefined },
    defaultValue: { type: [String, Number, Array], default: undefined },
    disabled: { type: Boolean, default: false },
    rovingFocus: { type: Boolean, default: true },
})
const emits = defineEmits(['update:modelValue'])
const forwarded = useForwardPropsEmits(props, emits)
const attrs = useAttrs()
</script>

<template>
    <ToggleGroupRoot
        v-bind="{ ...forwarded, ...attrs }"
        :class="cn(
            'inline-flex items-center gap-0.5 rounded-lg border border-border bg-muted/40 p-0.5',
            attrs.class,
        )"
    >
        <slot />
    </ToggleGroupRoot>
</template>
