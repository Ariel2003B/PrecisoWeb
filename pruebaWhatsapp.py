import requests

url = "https://apigatewaycenter.com/api/create-message"

payload={
'appkey': '25021554-256f-48ae-8e1e-e590a7810433',
'authkey': '7WdTy2nqUpn0a9rPxZuHKoGxCFcSVtDlVb1M8oTVpm0ic1hlTm',
'to': '593981491469',
'message': 'Una prueba desde python',

}
files=[

]
headers = {}

response = requests.request("POST", url, headers=headers, data=payload, files=files)

print(response.text)