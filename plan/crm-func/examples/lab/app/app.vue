<script setup lang="ts">
import { NButton, NTree } from 'naive-ui'
import Calendar from '@fullcalendar/vue3'
import day from '@fullcalendar/vue3/daygrid'
import ru from '@fullcalendar/vue3/locales/ru'
import classic from '@fullcalendar/vue3/themes/classic'
import '@fullcalendar/vue3/skeleton.css'
import '@fullcalendar/vue3/themes/classic/theme.css'
import '@fullcalendar/vue3/themes/classic/palette.css'
import { Stage, Layer, Rect } from 'vue-konva'
import { useVirtualizer } from '@tanstack/vue-virtual'
const el = ref<HTMLElement|null>(null)
const list=useVirtualizer({count:10000, getScrollElement:()=>el.value, estimateSize:()=>56, overscan:5})
const data = Array.from({length:1000},(_,i)=>({id:String(i),title:'Встреча '+i,start:'2026-12-'+String(i%28+1).padStart(2,'0')}))
const options = {plugins:[classic,day],initialDate:'2026-12-17',initialView:'dayGridMonth',locale:ru,dayMaxEvents:3,events:data}
const marked = ref(false)
</script>
<template>
  <NButton @click="marked=!marked">{{ marked?'Готово':'Проверить' }}</NButton>
  <NTree :data="[{key:'A',label:'Отдел',children:[{key:'B',label:'Команда'}]}]"/>
  <section ref="el" style="height:336px;overflow:auto"><div :style="{height:list.getTotalSize()+'px',position:'relative'}">
    <div v-for="i in list.getVirtualItems()" :key="i.index" :style="{position:'absolute',top:i.start+'px'}">{{i.index}}</div>
  </div></section>
  <Stage :config="{width:360,height:120}"><Layer><Rect :config="{width:55,height:55,fill:'red'}"/></Layer></Stage>
  <Calendar :options="options"/>
</template>
