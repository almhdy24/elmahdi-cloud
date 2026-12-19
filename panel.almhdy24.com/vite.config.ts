import {defineConfig} from 'vite'
import vue from '@vitejs/plugin-vue'
export default defineConfig({
 root:'src',publicDir:'../static',plugins:[vue()],
 build:{outDir:'../dist',emptyOutDir:true,assetsInlineLimit:0}
})
