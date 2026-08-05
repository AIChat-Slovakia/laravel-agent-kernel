<script setup>
import { SwitchRoot, SwitchThumb, useForwardPropsEmits } from 'radix-vue'
import { useAttrs } from 'vue'
import { cn } from '@/lib/utils'

defineOptions({ inheritAttrs: false })

const props = defineProps({
    checked: { type: Boolean, default: undefined },
    defaultChecked: { type: Boolean, default: undefined },
    disabled: { type: Boolean, default: false },
    name: { type: String, default: undefined },
    value: { type: String, default: undefined },
    required: { type: Boolean, default: false },
})
const emits = defineEmits(['update:checked'])
const forwarded = useForwardPropsEmits(props, emits)
const attrs = useAttrs()
</script>

<template>
    <SwitchRoot
        v-bind="{ ...forwarded, ...attrs }"
        :class="cn(
            'peer inline-flex h-5 w-9 shrink-0 cursor-pointer items-center rounded-full border-2 border-transparent transition-colors',
            'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
            'disabled:cursor-not-allowed disabled:opacity-50',
            'data-[state=checked]:bg-[#ec4899] data-[state=unchecked]:bg-input',
            attrs.class,
        )"
    >
        <SwitchThumb
            :class="cn(
                'pointer-events-none block h-4 w-4 rounded-full bg-white shadow-md ring-0 transition-transform',
                'data-[state=checked]:translate-x-4 data-[state=unchecked]:translate-x-0',
            )"
        />
    </SwitchRoot>
</template>
