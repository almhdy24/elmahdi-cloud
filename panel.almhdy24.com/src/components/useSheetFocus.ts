import {onBeforeUnmount,onMounted,type Ref} from 'vue'

// Some keyboards shrink only the visual viewport. Scroll just the open sheet.
export function useSheetFocus(sheet:Ref<HTMLDialogElement|undefined>){
 let frame=0
 function schedule(){
  cancelAnimationFrame(frame)
  frame=requestAnimationFrame(()=>{
   const dialog=sheet.value,field=document.activeElement,viewport=window.visualViewport
   if(!dialog?.open||!field?.matches('input,textarea,select')||!dialog.contains(field)||window.innerWidth>1023)return
   const rect=field.getBoundingClientRect(),bounds=dialog.getBoundingClientRect()
   const top=viewport?.offsetTop??0
   const bottom=Math.min(bounds.bottom,top+(viewport?.height??window.innerHeight))
   if(rect.bottom>bottom||rect.top<Math.max(bounds.top,top)){
    dialog.scrollBy({top:rect.top+rect.height/2-(Math.max(bounds.top,top)+bottom)/2})
   }
  })
 }
 onMounted(()=>{
  sheet.value?.addEventListener('focusin',schedule)
  window.visualViewport?.addEventListener('resize',schedule)
 })
 onBeforeUnmount(()=>{
  sheet.value?.removeEventListener('focusin',schedule)
  window.visualViewport?.removeEventListener('resize',schedule)
  cancelAnimationFrame(frame)
 })
}
