<script setup>
import { TooltipContent, TooltipPortal, useForwardPropsEmits } from 'radix-vue'
import { useAttrs } from 'vue'
import { cn } from '@/lib/utils'

defineOptions({ inheritAttrs: false })

const props = defineProps({
    side: { type: String, default: 'top' },
    sideOffset: { type: Number, default: 6 },
})
const emits = defineEmits(['escapeKeyDown', 'pointerDownOutside'])

const attrs = useAttrs()
const forwarded = useForwardPropsEmits(props, emits)
</script>

<template>
    <TooltipPortal>
        <TooltipContent
            v-bind="{ ...forwarded, ...attrs }"
            :class="cn(
                'z-50 max-w-xs rounded-md bg-foreground px-2.5 py-1.5 text-xs text-background shadow-md data-[state=delayed-open]:animate-in data-[state=delayed-open]:fade-in-0 data-[state=delayed-open]:zoom-in-95',
                attrs.class,
            )"
        >
            <slot />
        </TooltipContent>
    </TooltipPortal>
</template>
