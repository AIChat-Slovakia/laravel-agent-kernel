<script setup>
import { TabsContent } from 'radix-vue'
import { useAttrs } from 'vue'
import { cn } from '@/lib/utils'
defineOptions({ inheritAttrs: false })
const props = defineProps({ value: { type: [String, Number], required: true } })
const attrs = useAttrs()
</script>

<template>
    <TabsContent
        :value="props.value"
        v-bind="attrs"
        :class="cn('mt-4 focus-visible:outline-none', attrs.class)"
    >
        <slot />
    </TabsContent>
</template>
