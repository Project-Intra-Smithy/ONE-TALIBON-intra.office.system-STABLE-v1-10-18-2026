<?php
declare(strict_types=1);
require 'vendor/autoload.php';
$a=require 'bootstrap/app.php';
$a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\{User,Employee,Department};
use Illuminate\Support\Facades\DB;
try {
 if(app()->environment('testing')||config('app.debug')||config('mail.default')!=='log')throw new RuntimeException('Pilot target guard');
 $admin=User::findOrFail(1);
 if($admin->username!=='sysadmin'||$admin->role!=='system_admin'||!$admin->is_active||$admin->mfa_confirmed_at===null||$admin->employee?->id!==1)throw new RuntimeException('Preserved administrator access guard');
 if(User::count()!==1||Employee::count()!==1||Department::count()!==1)throw new RuntimeException('Post-reset baseline changed; inspect rather than duplicate fixtures');
 $before=$admin->getAttributes();
 $result=DB::transaction(function(){
  $entries=[
   ['key'=>'planning','code'=>'MPDO','name'=>'Municipal Planning and Development Office','short_name'=>'Planning','sort_order'=>30],
   ['key'=>'engineering','code'=>'ENG','name'=>'Municipal Engineering Office','short_name'=>'Engineering','sort_order'=>40],
  ];$result=['offices'=>[],'credentials'=>[]];
  foreach($entries as $entry){
   $d=Department::create(array_intersect_key($entry,array_flip(['code','name','short_name','sort_order']))+['branch'=>'executive','office_type'=>'department','is_active'=>true,'is_routable'=>true]);
   $pw=bin2hex(random_bytes(20)).'!7aA';$name='[UAT PILOT] '.ucfirst($entry['key']).' Head';
   $u=User::create(['name'=>$name,'username'=>'uat_'.$entry['key'].'_head','email'=>'uat_'.$entry['key'].'@synthetic.invalid','password'=>$pw,'role'=>'department_head','is_active'=>true]);
   $e=Employee::create(['employee_number'=>'UAT-PILOT-'.strtoupper($entry['code']),'full_name'=>$name,'work_email'=>$u->email,'user_id'=>$u->id,'department_id'=>$d->id,'position_title'=>'Synthetic Pilot Office Head','employment_status'=>'active']);
   $mfa=app(App\Services\MfaService::class);$secret=$mfa->ensureEnrollmentSecret($u);$u->refresh();
   $code=app(PragmaRX\Google2FA\Google2FA::class)->getCurrentOtp($secret);
   if(!$mfa->confirmEnrollment($u,$code))throw new RuntimeException('Pilot enrollment proof failed');
   app(App\Services\AuditLogger::class)->record(null,'uat.pilot.identity.provisioned','Operator-created synthetic pilot office/personnel fixture for staging round-trip test; not an official roster or HTTP onboarding claim.','allowed',User::class,$u->id);
   $result['offices'][]=['code'=>$d->code,'id'=>$d->id,'name'=>$d->name,'active'=>$d->is_active,'routable'=>$d->is_routable,'employee_id'=>$e->id];
   $result['credentials'][$entry['key']]=['username'=>$u->username,'password'=>$pw,'totp_secret'=>$secret,'role'=>$u->role,'user_id'=>$u->id,'employee_id'=>$e->id,'department_id'=>$d->id];
  }
  return $result;
 });
 if($admin->fresh()->getAttributes()!==$before)throw new RuntimeException('Administrator row changed');
 $result['original_admin_unchanged']=true;$result['counts']=['active_offices'=>Department::where('is_active',true)->count(),'users'=>User::count(),'employees'=>Employee::count(),'pilot_accounts'=>2];
 echo json_encode($result,JSON_THROW_ON_ERROR);
}catch(Throwable $e){fwrite(STDERR,'Pilot provisioning refused ['.get_class($e).']: '.$e->getMessage());exit(1);}
