from pathlib import Path
from zipfile import ZipFile,ZipInfo,ZIP_DEFLATED
import hashlib,os
os.umask(0o077)
root=Path(__file__).resolve().parents[1]
out=root/'release'
out.mkdir(exist_ok=True)
checks=[]
for app in ('api.almhdy24.com','panel.almhdy24.com'):
    folder=root/app
    if app.startswith('panel'):
        folder=folder/'dist'
        assert (folder/'index.html').is_file() and (folder/'.htaccess').is_file()
        assert all(p.name in ('assets','index.html','.htaccess','OFL.txt','robots.txt','404.html','404.css') for p in folder.iterdir())
    target=out/(app+'.zip')
    with ZipFile(target,'w') as z:
        for path in sorted(folder.rglob('*')):
            name=path.relative_to(folder).as_posix()
            assert not path.is_symlink()
            if path.is_dir() or name.endswith(('.gitignore','.gitkeep')):continue
            if name.startswith('writable/') and path.name not in ('.htaccess','index.html'):continue
            if name.startswith('vendor/codeigniter4/framework/') and not name.split('/')[3] in ('system','LICENSE','composer.json'):continue
            if '/tests/' in name or name.startswith('tests/'):continue
            if name.startswith('app/Database/'):continue
            assert not name.endswith(('.sqlite','.log','.pem','.key','.env','.backup','.txt.bak'))
            assert 'private/' not in name and not name.startswith('app/Database/Migrations/')
            contents=path.read_bytes()
            assert b'-----BEGIN PRIVATE KEY-----' not in contents
            info=ZipInfo(name)
            info.external_attr=0o100644<<16
            z.writestr(info,contents,compress_type=ZIP_DEFLATED)
    with ZipFile(target) as z:
        assert z.testzip() is None
        names=z.namelist()
        if app.startswith('api'):
            assert all(f in names for f in ('app/Cloud/project.sql','public/.htaccess','vendor/autoload.php','vendor/codeigniter4/framework/system/Boot.php','writable/cache/index.html','app/Controllers/Gateway.php'))
        else:
            assert 'index.html' in names and '.htaccess' in names
            assert not any(f.endswith(('.php','.ts','.vue','.map')) or 'node_modules' in f for f in names)
            for page in ['Overview','Login','Apps','Keys','Licenses','Config','Database','Analytics','Email','Notifications','Providers','Resources','Ai','Settings','Activity','Usage']:
                assert any(f.startswith('assets/'+page+'-') and f.endswith('.js') for f in names),page
    checks.append(hashlib.sha256(target.read_bytes()).hexdigest()+'  '+target.name)
    print(app,len(names),'files',target.stat().st_size,'bytes')
sdk=out/'elmahdi-cloud-dart.zip'
with ZipFile(sdk,'w',ZIP_DEFLATED) as z:
    # Every library file ships, so a new SDK file can never be left out of the zip.
    for name in sorted(str(f.relative_to(root/'sdk/dart')) for f in (root/'sdk/dart/lib').glob('*.dart'))+['README.md','pubspec.yaml']:
        z.write(root/'sdk/dart'/name,'elmahdi_cloud/'+name)
with ZipFile(sdk) as z:assert z.testzip() is None
checks.append(hashlib.sha256(sdk.read_bytes()).hexdigest()+'  '+sdk.name)
(out/'SHA256SUMS').write_text('\n'.join(checks)+'\n')
