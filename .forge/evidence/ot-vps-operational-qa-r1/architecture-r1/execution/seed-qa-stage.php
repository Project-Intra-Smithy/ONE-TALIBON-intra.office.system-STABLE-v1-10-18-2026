<?php
declare(strict_types=1);
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\{User,Employee,Department,WorkflowTransaction,TransactionEvent,CalendarEvent};
use Illuminate\Support\Facades\DB;
try {
 if (app()->environment('testing') || config('app.debug') || config('mail.default')!=='log') throw new RuntimeException('Target guard');
 $original=User::where('id','<=',15)->orderBy('id')->get()->map(fn($u)=>$u->getAttributes())->all();
 if (User::where('id','<=',15)->where('is_active',true)->pluck('id')->all()!==[1]) throw new RuntimeException('Cleanup guard');
 if (User::where('username','like','qa_r1_%')->exists()) throw new RuntimeException('Namespace already seeded; inspect receipt, never overwrite');
 $result=DB::transaction(function() {
  $roles=[['eng','ENG','employee'],['planning','MPDO','department_head'],['budget','BUDGET','department_staff'],['hr','HRMO','hr_officer'],['legislative','SB','legislative_staff'],['mayor','MAYOR','mayor_staff']];
  $credentials=[];$actors=[];$employees=[];
  foreach($roles as [$key,$office,$role]) {
   $dept=Department::where('code',$office)->where('is_active',true)->sole();
   $password=bin2hex(random_bytes(24)).'!aA7';
   $user=User::create(['name'=>'SYNTHETIC QA R1 '.ucfirst($key),'username'=>'qa_r1_'.$key,'email'=>'qa_r1_'.$key.'@synthetic.invalid','role'=>$role,'password'=>$password,'is_active'=>true]);
   if($key==='eng') {$employee=Employee::where('employee_number','SYN-QA-R1-ENG-001')->sole();if($employee->user_id!==null)throw new RuntimeException('Employee occupied');$employee->user_id=$user->id;$employee->save();}
   else $employee=Employee::create(['employee_number'=>'SYN-QA-R1-'.strtoupper($key).'-001','full_name'=>$user->name,'user_id'=>$user->id,'department_id'=>$dept->id,'position_title'=>'Synthetic QA '.$role,'employment_status'=>'active']);
   $secret=null;
   if($role!=='employee') {
    $mfa=app(App\Services\MfaService::class);$secret=$mfa->ensureEnrollmentSecret($user);$user->refresh();
    $proof=app(PragmaRX\Google2FA\Google2FA::class)->getCurrentOtp($secret);
    if(!$mfa->confirmEnrollment($user,$proof))throw new RuntimeException('Synthetic enrollment proof refused');
   }
   app(App\Services\AuditLogger::class)->record(null,'qa.fixture.identity.created','Engineer-authorized synthetic QA fixture provisioned by offline operator; no HTTP authentication claimed.','allowed',User::class,$user->id);
   $credentials[$key]=['username'=>$user->username,'password'=>$password,'totp_secret'=>$secret,'role'=>$role,'user_id'=>$user->id];$actors[]=$user->fresh();$employees[]=$employee;
  }
  // Directory scale is additive, synthetic and contains no real HR identifiers.
  for($i=1;$i<=114;$i++) {$owner=$employees[($i-1)%6];Employee::create(['employee_number'=>sprintf('SYN-QA-R1-DIR-%03d',$i),'full_name'=>sprintf('SYNTHETIC QA R1 Personnel %03d',$i),'department_id'=>$owner->department_id,'position_title'=>'Synthetic directory fixture','employment_status'=>'active']);}
  $topics=['Road inspection coordination','Drainage maintenance survey','Community facility inventory','Water point inspection','Office supplies assessment','Public space maintenance','Training logistics','Records indexing exercise'];
  for($i=1;$i<=96;$i++) {
   $k=($i-1)%6;$actor=$actors[$k];$emp=$employees[$k];
   $t=WorkflowTransaction::create(['reference_no'=>sprintf('SYN-QA-R1-%04d',$i),'transaction_type'=>'internal_request','title'=>sprintf('[SYNTHETIC QA R1] %s %03d',$topics[($i-1)%8],$i),'description'=>'Synthetic operational fixture only. No official request, approval, routing rule or service commitment.','priority'=>['normal','high','urgent'][$i%3],'origin_department_id'=>$emp->department_id,'current_department_id'=>$emp->department_id,'created_by_user_id'=>$actor->id,'assigned_employee_id'=>$i%4===0?null:$emp->id,'assigned_to_user_id'=>$i%4===0?null:$actor->id,'status'=>'submitted','received_at'=>now()->subDays($i%9),'due_at'=>now()->addDays(($i%15)-5)]);
   TransactionEvent::create(['transaction_id'=>$t->id,'actor_user_id'=>$actor->id,'to_department_id'=>$emp->department_id,'to_assigned_employee_id'=>$t->assigned_employee_id,'action'=>'created','new_status'=>'submitted','remarks'=>'Synthetic QA initial-state fixture, not a claimed business action.','created_at'=>now()]);
  }
  for($i=1;$i<=24;$i++){$k=($i-1)%6;$start=now()->startOfDay()->addDays(($i%13)-3)->addHours(9+$i%5);CalendarEvent::create(['event_key'=>'syn-qa-r1-'.$i,'event_type'=>'meeting','title'=>'[SYNTHETIC QA R1] Coordination exercise '.$i,'description'=>'Synthetic departmental calendar fixture; no invitations or actual municipal meeting.','scope'=>'department','department_id'=>$employees[$k]->department_id,'source_domain'=>'qa_fixture','priority'=>'normal','starts_at'=>$start,'ends_at'=>$start->copy()->addHour(),'all_day'=>false,'location'=>'Synthetic QA room','status'=>'scheduled','created_by_user_id'=>$actors[$k]->id]);}
  return ['credentials'=>$credentials,'counts'=>['new_role_accounts'=>6,'new_employees_this_script'=>119,'employee_registered_in_browser'=>1,'synthetic_work_requests'=>96,'request_events'=>96,'calendar_events'=>24],'tasks'=>'Create via genuine authenticated browser; service requires session actor'];
 });
 $after=User::where('id','<=',15)->orderBy('id')->get()->map(fn($u)=>$u->getAttributes())->all();
 if($original!==$after)throw new RuntimeException('Original identity preservation check failed');
 $result['original_15_identities_unchanged']=true;
 echo json_encode($result,JSON_THROW_ON_ERROR);
} catch(Throwable $e){fwrite(STDERR,'Fixture stage refused ['.get_class($e).']: '.$e->getMessage());exit(1);}
