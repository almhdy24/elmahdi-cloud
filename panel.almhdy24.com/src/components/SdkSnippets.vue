<script setup lang="ts">
import {computed,ref} from 'vue'
import {ctx,data,scopesFor} from '../api'
import CodeSnippet from './ui/CodeSnippet.vue'
import Badge from './ui/Badge.vue'
const app=ref(data.value.apps[0]?.slug||'')
const selected=computed(()=>data.value.apps.find(a=>a.slug===app.value))
const platform=computed(()=>selected.value?.platform||'android')
const head=computed(()=>`import 'package:elmahdi_cloud/elmahdi_cloud_app.dart';\nimport 'package:elmahdi_cloud/elmahdi_cloud_auth.dart';\n`)
const ids=computed(()=>`project: '${ctx.project}',\n  environment: '${ctx.env}',\n  app: '${app.value}',\n  publicKey: 'ecp_...',   // the key shown once when issued`)
const items=computed(()=>[
 {title:'الإعدادات والإشعارات والأحداث والأعطال',need:['config.read','notices.read','events.write','crash.write'],code:
`${head.value}
final cloud = CloudApp(
  ${ids.value}
  platform: '${platform.value}',
  version: '1.0.0',
);

final config = await cloud.config();
if (config.status.maintenance) { /* show config.status.maintenanceMessage */ }
if (config.status.updateRequired) { /* ask for ${'$'}{config.status.minVersion} */ }
final notices = await cloud.notices();
await cloud.track(['opened_app']);
// In your global error handler:
await cloud.reportCrash(error, stack);`},
 {title:'الحسابات',need:['auth.start'],code:
`${head.value}
final auth = CloudAuth(
  ${ids.value}
);

await auth.register('me@example.com', 'a-long-password', name: 'Name');
await auth.login('me@example.com', 'a-long-password');
await auth.logout();`},
 {title:'المستندات',need:['documents.read','documents.write'],code:
`${head.value}
// auth is the signed-in CloudAuth from above.
final notes = CloudDocuments(auth, 'notes');

final id = await notes.create({'title': 'First'});
final doc = await notes.get(id);
final revision = await notes.edit(id, doc.revision, {'title': 'Edited'});
final (page, next) = await notes.list();
await notes.delete(id, revision);`},
 {title:'مزامنة التغييرات',need:['documents.read'],code:
`${head.value}
var cursor = 0;
final feed = await notes.changes(cursor: cursor);
// Apply feed changes locally, store the cursor the reply gives you.
// If the reply says reset, drop the local cache and start again from 0.`}
])
const missing=(need:string[])=>need.filter(s=>!scopesFor(app.value).includes(s))
</script>
<template>
<section class="ui-card" aria-labelledby="sdk-title"><h2 id="sdk-title" class="ui-card-title">ربط تطبيق Flutter</h2>
 <p class="hint">الأمثلة تستخدم نقطة النهاية الحقيقية <bdi dir="ltr">https://api.almhdy24.com</bdi> ومفتاحاً عاماً <bdi dir="ltr">ecp_</bdi>. ضع المفتاح الذي أصدرته مكان النقاط. لا تضع مفتاح خادم <bdi dir="ltr">ecs_</bdi> في أي تطبيق.</p>
 <label v-if="data.apps.length">التطبيق<select v-model="app"><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}}</option></select></label>
 <p v-else>سجّل تطبيقاً أولاً من صفحة Apps.</p>
 <template v-if="app"><div v-for="i in items" :key="i.title" class="snippet"><h3>{{i.title}}</h3>
  <p class="hint">الصلاحيات المطلوبة في المفتاح: <bdi dir="ltr">{{i.need.join(' · ')}}</bdi>
   <Badge v-if="missing(i.need).length" tone="warn">ناقصة في التطبيق: {{missing(i.need).join('، ')}}</Badge><Badge v-else tone="ok">متاحة للتطبيق</Badge></p>
  <CodeSnippet :code="i.code" lang="dart" :label="i.title"/></div></template>
</section>
</template>
