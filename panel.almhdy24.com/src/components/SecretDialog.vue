<script setup lang="ts">
import {ref,onMounted} from 'vue'
import {secret,secretMeta,secretTitle,forgetSecret,ctx,date} from '../api'
import CopyValue from './CopyValue.vue'
const dialog=ref<HTMLDialogElement>(),ack=ref(false)
onMounted(()=>dialog.value?.showModal())
function close(){if(ack.value)forgetSecret()}
</script>
<template>
<dialog ref="dialog" :aria-label="secretTitle" @cancel.prevent="close">
 <h2>{{secretTitle}}</h2>
 <bdi class="env" :data-env="ctx.env">{{ctx.env}}</bdi> <bdi v-if="secretMeta?.kind">{{secretMeta.kind==='server'?'Key خادم (سرّي)':secretMeta.kind==='public'?'Key عام للـ App':secretMeta.kind}}</bdi>
 <pre v-if="secretMeta?.scopes?.length">{{secretMeta.scopes.join(' · ')}}</pre>
 <CopyValue :value="secret" :message="secretMeta?.until?'كود التفعيل: '+secret+'\nصالح حتى '+date(secretMeta.until):undefined"  :label="secretMeta?.until?'انسخ الكود':'انسخ الـ Key'"/>
 <p v-if="secretMeta?.kind==='public'">هذا الـ Key العام يدخل الـ App. الـ Keys السرية <bdi dir="ltr">(ecs_)</bdi> للخادم فقط، ولا تدخل App أبداً.</p>
 <p v-else>ما تظهر هذه القيمة مرة ثانية.</p>
 <label class="check"><input v-model="ack" type="checkbox">{{secretMeta?.until?'نسخت الكود وحفظته':'نسخت الـ Key وحفظته'}}</label>
 <button :disabled="!ack" @click="close">إغلاق</button>
</dialog>
</template>
