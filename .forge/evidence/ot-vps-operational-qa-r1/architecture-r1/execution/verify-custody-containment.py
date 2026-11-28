from pathlib import Path
exec(compile(Path(__file__).with_name('qa-linked-scenarios.py').read_text().split('receipt=Path')[0],'qa-session-support','exec'))
p=Session('planning');r=p.send('/transactions/198/transition',{'action':'close','remarks':'Synthetic QA containment verification; supported fail-closed guard must refuse before reservation.'})
assert r.status==422
body=json.loads(r.read());assert 'N03 custody environment is authorized' in body['errors']['action'][0]
assert p.props('/transactions/198')['transaction']['status']=='for_review';p.logout()
report={'original_close_http_status':500,'original_exception_class':'ValueError','original_message':'First element must contain a non-empty program name','source_path':'app/Services/Custody/Broker/ProcessStorageBrokerClient.php','source_lines':[151,178],'original_request_id':'e414ea84-4192-44ff-bd24-72a5517a4ca4','synthetic_request_id':198,'containment_http_status':422,'supported_unconfigured_epoch_guard':True,'business_status_unchanged':'for_review','ready_for_siris_qa':False,'next_owner':'Engineer KIRCH: authorize a bounded transport/broker executable correction and its exact new release tuple; preserve accepted source and current data pending that decision'}
Path(__file__).with_name('custody-blocker-receipt.json').write_text(json.dumps(report,indent=2)+'\n');print(json.dumps(report))
