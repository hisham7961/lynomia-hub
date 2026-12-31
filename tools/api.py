import json,sys,urllib.request,urllib.error,uuid,os
B='http://localhost:8123/api/mobile/v1/'
def call(m,p,b=None,t=None):
    h={'Accept':'application/json','Content-Type':'application/json','X-Platform':'android','X-App-Version':'0.3.0','X-Installation-Id':'11111111-1111-4111-8111-111111111111','X-Device-Installation-Id':'11111111-1111-4111-8111-111111111111'}
    if t:h['Authorization']='Bearer '+t
    r=urllib.request.Request(B+p,json.dumps(b).encode() if b is not None else None,h,method=m)
    try:
        x=urllib.request.urlopen(r);return x.status,json.loads(x.read())
    except urllib.error.HTTPError as e:
        s=e.read()
        try:return e.code,json.loads(s)
        except:return e.code,s[:200]
def shape(v,d=0):
    if isinstance(v,dict):return '{'+', '.join(k+':'+shape(x,d+1) for k,x in list(v.items())[:30])+'}' if d<6 else '{}'
    if isinstance(v,list):return '['+(shape(v[0],d+1) if v else '')+']'
    if isinstance(v,str):return repr(v[:28])
    return json.dumps(v)
def tok():
    f='/tmp/w/tok'
    if os.path.exists(f):
        t=open(f).read()
        if call('GET','me',None,t)[0]==200:return t
    s,j=call('POST','auth/login',{'email':'owner@lynomia.com','password':'<DEMO_PASSWORD>','installation_uuid':'11111111-1111-4111-8111-111111111111','platform':'android','device_name':'emu'})
    if s!=200:print(s,j);sys.exit()
    t=j['data']['access_token'] if 'access_token' in j['data'] else j['data']['tokens']['access_token'];open(f,'w').write(t);return t
if __name__=='__main__':
    t=tok()
    for p in sys.argv[1:]:
        s,j=call('GET',p,None,t);print('##',p,s,shape(j)[:1500])
