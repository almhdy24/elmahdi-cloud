<script setup lang="ts">
import {computed,onBeforeUnmount,onMounted,ref,watch} from 'vue'
import {data,date,ctx,link,formatPlatform} from '../api'
import Dialog from '../components/Dialog.vue'
import Sheet from '../components/ui/Sheet.vue'
import Badge from '../components/ui/Badge.vue'
import EmptyState from '../components/ui/EmptyState.vue'
import CodeSnippet from '../components/ui/CodeSnippet.vue'
import Skeleton from '../components/ui/Skeleton.vue'
import {feedbackContext,feedbackState as fb,loadTickets,openTicket,closeTicket,updateTicket,sendReply,deleteTicket,exportJson,fileUrl,sizeText,bytes,kinds,statuses,statusTone,kindWord,statusWord,snippet} from '../feedback'
// Inbox for feedback and bug reports. Tickets are read from the API on demand; nothing here is stored in the browser.
const apps=computed(()=>data.value.apps.filter(a=>a.scopes.includes('feedback.write')))
const noScope=computed(()=>apps.value.length===0)
const chips=computed(()=>[{id:'',label:'Active',n:fb.counts.new+fb.counts.open+fb.counts.resolved},{id:'new',label:'New',n:fb.counts.new},{id:'open',label:'Open',n:fb.counts.open},
 {id:'resolved',label:'Resolved',n:fb.counts.resolved},{id:'spam',label:'Spam',n:fb.counts.spam}])
const reply=ref(''),notify=ref(true),status=ref('new'),tags=ref(''),note=ref(''),confirmDelete=ref(false),exportState=ref('')
const sample=computed(()=>snippet(ctx.project,ctx.env,apps.value[0]?.slug||ctx.target||'my-app'))
let timer=0
function search(){clearTimeout(timer);timer=window.setTimeout(()=>void loadTickets(),300)}
function pick(id:string){fb.filters.status=id;void loadTickets()}
const d=computed(()=>fb.detail)
watch(d,(t,previous)=>{
 if(t?.id!==previous?.id){reply.value='';confirmDelete.value=false}
 if(!t)return
 status.value=t.status;tags.value=t.labels.join(', ');note.value=t.note||''
})
const replyBytes=computed(()=>bytes(reply.value))
const replyProblem=computed(()=>replyBytes.value>fb.limits.reply_bytes?'The reply is longer than '+fb.limits.reply_bytes+' bytes.':'')
const noteProblem=computed(()=>bytes(note.value)>fb.limits.note_bytes?'The note is longer than '+fb.limits.note_bytes+' bytes.':'')
const tagList=computed(()=>tags.value.split(/[,\s]+/).map(x=>x.trim().toLowerCase()).filter(Boolean))
const tagProblem=computed(()=>{
 if(tagList.value.length>fb.limits.labels)return 'Use at most '+fb.limits.labels+' tags.'
 if(new Set(tagList.value).size!==tagList.value.length)return 'Each tag can appear once.'
 const bad=tagList.value.find(x=>!/^[a-z0-9][a-z0-9_-]{0,23}$/.test(x))
 return bad?'The tag "'+bad+'" is not allowed. Use lowercase letters, digits, hyphens and underscores, up to 24 characters.':''
})
const changed=computed(()=>!!d.value&&(status.value!==d.value.status||tagList.value.join(',')!==d.value.labels.join(',')||note.value!==(d.value.note||'')))
async function save(){
 if(!d.value||tagProblem.value||noteProblem.value)return
 await updateTicket(d.value.id,{status:status.value,labels:tagList.value,note:note.value})
}
async function send(){
 if(!d.value||!reply.value.trim()||replyProblem.value)return
 if(await sendReply(d.value.id,reply.value,notify.value&&!!d.value.contact))reply.value=''
}
async function toggleUnread(){if(d.value)await updateTicket(d.value.id,{unread:true})}
async function download(){
 exportState.value=''
 try{
  const text=await exportJson()
  if(!text)return
  const url=URL.createObjectURL(new Blob([text],{type:'application/json'}))
  const a=document.createElement('a')
  a.href=url;a.download='feedback-'+ctx.project+'-'+ctx.env+'.json';a.rel='noopener'
  document.body.appendChild(a);a.click();a.remove()
  setTimeout(()=>URL.revokeObjectURL(url),4000)
  exportState.value='Exported the first 50 tickets of this filter.'
 }catch{exportState.value='The export failed. Try again.'}
}
onMounted(()=>{if(ctx.target&&!fb.filters.app)fb.filters.app=ctx.target;void loadTickets()})
onBeforeUnmount(()=>{clearTimeout(timer);feedbackContext.reset()})
</script>
<template>
<section v-if="noScope" data-test="feedback-noscope">
 <EmptyState title="No app can send feedback yet" text="Turn on the feedback.write scope for an app, then issue a new public key. The app sends reports with the SDK and they appear here.">
  <RouterLink class="ui-btn ui-btn-primary" :to="link('apps')">Open Apps</RouterLink></EmptyState>
 <CodeSnippet :code="sample" lang="dart" label="Feedback SDK example"/>
</section>
<template v-else>
 <div class="fb-chips" role="group" aria-label="Status">
  <button v-for="c in chips" :key="c.id" type="button" class="fb-chip" :aria-pressed="fb.filters.status===c.id" @click="pick(c.id)">{{c.label}} <b>{{c.n}}</b></button>
 </div>
 <div class="tools fb-tools">
  <input v-model="fb.filters.search" type="search" dir="auto" maxlength="80" placeholder="Search message, contact, tag or ID" aria-label="Search feedback" @input="search" @keydown.enter="loadTickets()">
  <select v-model="fb.filters.kind" aria-label="Type" @change="loadTickets()"><option value="">All types</option><option v-for="(label,k) in kinds" :key="k" :value="k">{{label}}</option></select>
  <select v-if="apps.length>1" v-model="fb.filters.app" aria-label="App" @change="loadTickets()"><option value="">All apps</option><option dir="auto" v-for="a in apps" :key="a.slug" :value="a.slug">{{a.name}}</option></select>
  <label class="check"><input v-model="fb.filters.unread" type="checkbox" @change="loadTickets()"><span>Unread only <small v-if="fb.counts.unread">{{fb.counts.unread}} unread</small></span></label>
  <button type="button" @click="download">Export JSON</button>
 </div>
 <p v-if="exportState" class="hint" role="status">{{exportState}}</p>
 <p v-if="fb.problem" class="warning" role="alert">{{fb.problem}} <button type="button" @click="loadTickets()">Retry</button></p>
 <div v-if="!fb.loaded&&!fb.problem" class="page-skeleton"><Skeleton :lines="4" height="56px"/></div>
 <section v-else-if="fb.loaded&&!fb.tickets.length" class="ui-card" data-test="feedback-empty">
  <EmptyState :title="fb.filters.search||fb.filters.kind||fb.filters.unread||fb.filters.status?'No feedback matches these filters':'No feedback yet'"
   :text="fb.filters.search||fb.filters.kind||fb.filters.unread||fb.filters.status?'Clear a filter to see more.':'Reports your apps send with the SDK appear here. Add this to an app to try it.'">
   <button v-if="fb.filters.search||fb.filters.kind||fb.filters.unread||fb.filters.status" type="button" @click="Object.assign(fb.filters,{status:'',kind:'',search:'',unread:false});loadTickets()">Clear filters</button></EmptyState>
  <CodeSnippet v-if="!fb.filters.search&&!fb.filters.kind&&!fb.filters.unread&&!fb.filters.status" :code="sample" lang="dart" label="Feedback SDK example"/>
 </section>
 <ul v-else-if="fb.tickets.length" class="fb-list" aria-label="Feedback">
  <li v-for="t in fb.tickets" :key="t.id">
   <button type="button" class="fb-row" :data-unread="t.unread||undefined" @click="openTicket(t.id)">
    <span class="fb-dot" :aria-label="t.unread?'Unread':undefined" :role="t.unread?'img':undefined"></span>
    <span class="fb-main"><bdi class="fb-text" dir="auto">{{t.preview||'(no text)'}}</bdi>
     <small class="fb-meta"><Badge :tone="statusTone(t.status)">{{statusWord(t.status)}}</Badge> <span>{{kindWord(t.kind)}}</span> · <bdi>{{t.app}}</bdi>
      <template v-if="t.app_version"> · <bdi>{{t.app_version}}</bdi></template><template v-if="t.platform"> · {{formatPlatform(t.platform)}}</template>
      <template v-if="t.replies"> · {{t.replies}} {{t.replies===1?'reply':'replies'}}</template><template v-if="t.attachments"> · {{t.attachments}} {{t.attachments===1?'file':'files'}}</template>
      <template v-for="l in t.labels" :key="l"> <code>{{l}}</code></template></small></span>
    <time class="fb-time">{{date(t.created)}}</time>
   </button>
  </li>
 </ul>
 <p v-if="fb.more" class="tools"><button type="button" :disabled="fb.loading" @click="loadTickets(true)">{{fb.loading?'Loading…':'Load more'}}</button></p>
</template>

<Sheet v-if="d" title="Feedback" @close="closeTicket">
 <div class="fb-detail">
  <p class="fb-meta"><Badge :tone="statusTone(d.status)">{{statusWord(d.status)}}</Badge> <span>{{kindWord(d.kind)}}</span> · <bdi>{{d.app}}</bdi> · <time>{{date(d.created)}}</time></p>
  <p v-if="fb.detailProblem" class="warning" role="alert">{{fb.detailProblem}}</p>
  <blockquote class="fb-message" dir="auto">{{d.message}}</blockquote>
  <dl class="facts">
   <dt>App version</dt><dd><bdi>{{d.app_version||'Not sent'}}</bdi></dd>
   <dt>Platform</dt><dd>{{d.platform?formatPlatform(d.platform):'Not sent'}}</dd>
   <dt>Language</dt><dd><bdi>{{d.locale||'Not sent'}}</bdi></dd>
   <dt>Contact</dt><dd><bdi dir="auto">{{d.contact||'None left'}}</bdi></dd>
   <dt>Account</dt><dd>{{d.account?'Signed in':'Anonymous'}}</dd>
   <dt>Device ID</dt><dd><code>{{d.installation||'unknown'}}</code></dd>
   <template v-for="(v,k) in d.extra" :key="k"><dt><bdi>{{k}}</bdi></dt><dd><bdi dir="auto">{{v}}</bdi></dd></template>
  </dl>
  <section v-if="d.files?.length" aria-labelledby="fb-files"><h3 id="fb-files">Attachments</h3>
   <p class="hint">Private links that expire in 5 minutes. Reopen the ticket for fresh links.</p>
   <ul class="fb-files"><li v-for="f in d.files" :key="f.id">
    <a v-if="fileUrl(f)" :href="fileUrl(f)" target="_blank" rel="noopener noreferrer"><img v-if="f.image" :src="fileUrl(f)" :alt="f.name" loading="lazy" class="fb-thumb"><bdi dir="auto">{{f.name}}</bdi></a>
    <bdi v-else dir="auto">{{f.name}}</bdi> <small>{{sizeText(f.bytes)}}</small></li></ul></section>
  <section aria-labelledby="fb-replies"><h3 id="fb-replies">Replies</h3>
   <p v-if="!d.reply_list?.length" class="hint">No reply yet. A reply is public: the person sees it in the app.</p>
   <ol v-else class="fb-replies"><li v-for="r in d.reply_list" :key="r.n"><bdi dir="auto" class="fb-reply">{{r.body}}</bdi><small>{{date(r.created)}}<template v-if="r.mailed"> · emailed</template></small></li></ol>
   <label>Reply<textarea v-model="reply" dir="auto" rows="4" :aria-invalid="!!replyProblem" aria-describedby="reply-count"/></label>
   <small id="reply-count" :class="{danger:!!replyProblem}" role="status">{{replyProblem||replyBytes+' of '+fb.limits.reply_bytes+' bytes'}}</small>
   <label v-if="d.contact" class="check"><input v-model="notify" type="checkbox"><span>Also email the reply to <bdi dir="auto">{{d.contact}}</bdi><small>Sent only if this app has email turned on.</small></span></label>
   <p v-else class="hint">This person left no contact, so no email is sent.</p>
   <div class="actions"><button type="button" class="primary" :disabled="fb.working||!reply.trim()||!!replyProblem" @click="send">Send reply</button></div>
  </section>
  <section aria-labelledby="fb-triage"><h3 id="fb-triage">Triage</h3>
   <label>Status<select v-model="status"><option v-for="(label,k) in statuses" :key="k" :value="k">{{label}}</option></select></label>
   <label>Tags<input v-model="tags" dir="ltr" placeholder="crash, p1" :aria-invalid="!!tagProblem" autocapitalize="none" autocomplete="off"></label>
   <small v-if="tagProblem" class="danger" role="alert">{{tagProblem}}</small>
   <label>Internal note<textarea v-model="note" dir="auto" rows="3" :aria-invalid="!!noteProblem"/></label>
   <small :class="{danger:!!noteProblem}" role="status">{{noteProblem||'Only you can see this note. '+bytes(note)+' of '+fb.limits.note_bytes+' bytes.'}}</small>
   <div class="actions"><button type="button" class="primary" :disabled="fb.working||!changed||!!tagProblem||!!noteProblem" @click="save">Save changes</button>
    <button type="button" :disabled="fb.working" @click="toggleUnread">Mark unread</button>
    <button type="button" class="danger-action" @click="confirmDelete=true">Delete…</button></div>
  </section>
 </div>
</Sheet>
<Dialog v-if="confirmDelete&&d" title="Delete this feedback?" tone="danger" confirm="Delete permanently" password
 description="The message, replies and attachments are erased and cannot be recovered."
 :submit="(pw)=>deleteTicket(d!.id,pw)" @close="confirmDelete=false"/>
</template>
