<script setup lang="ts">
import ErrorChip from './ErrorChip.vue'
import {ref,onMounted} from 'vue'
import {request,run,view,refresh,clear,sessionLost,busy,error,errorCode,inform} from '../api'
const modal=ref<HTMLDialogElement>(),password=ref(''),otp=ref('')
onMounted(()=>{error.value='';errorCode.value='';modal.value?.showModal()})
async function login(){
 await run(async()=>{
  await request('login',{password:password.value,otp:otp.value,remember:false})
  sessionLost.value=false
  if(!view.value)await refresh()
  else inform('عادت الجلسة. أعد إرسال طلبك.')
 })
}
function cancel(){if(!busy.value)clear()}
</script>
<template>
<dialog ref="modal" @cancel.prevent="cancel" aria-labelledby="resume-title">
 <form @submit.prevent="login">
  <h2 id="resume-title">انتهت الجلسة</h2>
  <p>سجّل الدخول لمتابعة العمل. لن يُعاد إرسال طلبك تلقائياً.</p>
  <label>كلمة المرور<input dir="ltr" type="password" required v-model="password" autocomplete="current-password"></label>
  <label>رمز المصادقة<input dir="ltr" inputmode="numeric" maxlength="6" required pattern="[0-9]{6}" autocomplete="one-time-code" v-model="otp"></label>
  <p class="error-text" role="alert">{{error}} <ErrorChip/></p>
  <div class="actions"><button class="primary" :disabled="busy">تسجيل الدخول</button>
  <button type="button" :disabled="busy" @click="cancel">خروج وتجاهل التعديلات</button></div>
 </form>
</dialog>
</template>
