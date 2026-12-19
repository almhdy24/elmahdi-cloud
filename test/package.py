import tempfile,zipfile,subprocess,time,requests,shutil,os
from pathlib import Path
with tempfile.TemporaryDirectory(dir='test') as directory:
    with zipfile.ZipFile('release/api.almhdy24.com.zip') as z:z.extractall(directory)
    shutil.copytree('private/production/cloud',directory+'/writable/cloud')
    subprocess.run(['php','preflight.php'],cwd=directory,check=True)
    host='http://127.0.0.1:8791/'
    server=subprocess.Popen(['php','-S','127.0.0.1:8791','-t','public','public/index.php'],cwd=directory,
        env={**os.environ,'app.baseURL':host,'app.forceGlobalSecureRequests':'false'},stderr=subprocess.DEVNULL)
    try:
        time.sleep(.7)
        assert requests.get(host).json()['service']=='Elmahdi Cloud'
        headers={'Origin':'https://panel.almhdy24.com','X-Cloud-Console':'1'}
        assert requests.post(host+'api/v1/owner/view',json={},headers=headers).status_code==401
        assert requests.get(host+'api/v1/projects/waraqatak/envs/prod/config').status_code==404
        print('Extracted package and fresh production seed copy passed')
    finally:
        server.terminate()
        server.wait()
