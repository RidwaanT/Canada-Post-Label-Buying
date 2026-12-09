<?php
/** Exercises real multi-batch orchestration against an asynchronous fake carrier. */
require __DIR__.'/manifest-visibility.php';
require __DIR__.'/../includes/class-wlp-settings.php';
function add_option($key,$value,$unused='',$autoload=false): bool { if (isset($GLOBALS['options'][$key])) return false; $GLOBALS['options'][$key]=$value;return true; }
function update_option($key,$value,$autoload=false): bool { $GLOBALS['options'][$key]=$value;return true; }
function delete_option($key): void { unset($GLOBALS['options'][$key]); }
class WLP_Canada_Post_Client {
 public static array $posts=[];
 public static int $polls=0;
 public static bool $failSecond=false;
 public static bool $confirmed=false;
 public function contract_is_sandbox(): bool { return true; }
 public function contract_transport($method,$url,$body='',$accept=''): string {
  if ($method==='POST') {
   if (self::$failSecond && count(self::$posts)===1) { throw new RuntimeException('Carrier timeout'); }
   self::$posts[]=$body;
   return '<manifests><link rel="manifest" href="https://example.com/manifest/'.count(self::$posts).'"/></manifests>';
  }
  if (str_contains($url,'/shipment/')) { $id=basename($url);return '<shipment-info><shipment-id>'.$id.'</shipment-id><tracking-pin>'.$id.'</tracking-pin><shipment-status>created</shipment-status></shipment-info>'; }
  ++self::$polls;
  if (self::$confirmed) { return '<manifest><po-number>P000000001</po-number><link rel="artifact" href="https://example.com/manifest.pdf"/></manifest>'; }
  return '<manifest><po-number>EMPTY</po-number></manifest>';
 }
}
foreach ((new ReflectionClass(WLP_Settings::class))->getConstants() as $name=>$value) { if (str_starts_with($name,'OPTION_ORIGIN_')) $GLOBALS['options'][$value]='Example'; }
$GLOBALS['options'][WLP_Settings::OPTION_CUSTOMER]='123456';
$GLOBALS['options'][WLP_Settings::OPTION_CONTRACT]='123456';
$GLOBALS['options'][WLP_Settings::OPTION_PICKUP]='yes';
$GLOBALS['options'][WLP_Settings::OPTION_ORIGIN_POSTAL]='K1A0B1';
$config=WLP_Contract_Shipping::config();$batches=[];$tokens=[];
foreach (['first'=>[1,2],'second'=>[3,4,5]] as $key=>$ids) {
 $batches[$key]=['day'=>'2026-10-01','config'=>$config,'state'=>'open','shipments'=>[],'manifests'=>[]];
 foreach ($ids as $id) {
  $GLOBALS['orders'][$id]=new WC_Order(['shipment_id'=>(string)$id,'shipped_at'=>'2026-10-02']);
  $batches[$key]['shipments']['r'.$id]=['order'=>$id,'package'=>'primary:0','state'=>'created','result'=>['shipment_id'=>(string)$id,'tracking_number'=>(string)$id]];
  $tokens[]=hash('sha256',$key.'|r'.$id);
 }
}
$input=['ready'=>'yes','pickup_day'=>wp_date('Y-m-d'),'handoff_id'=>'hamilton-pickup','parcels'=>$tokens];
$run=new ReflectionMethod(WLP_Contract_Shipping::class,'finish_day');
$GLOBALS['options']['wlp_contract_batches_v1']=$batches;
$run->invoke(null,$input);
$saved=$GLOBALS['options']['wlp_contract_batches_v1'];
check(count(WLP_Canada_Post_Client::$posts)===2 && WLP_Canada_Post_Client::$polls===0,'Both batches must be sent without waiting for manifest PDFs.');
check($saved['first']['pending']===['r1','r2'] && $saved['second']['pending']===['r3','r4','r5'],'All five selected parcels must be durably awaiting confirmation.');
try { $run->invoke(null,$input);throw new LogicException('Unexpected retry'); } catch (RuntimeException $e) { check(count(WLP_Canada_Post_Client::$posts)===2,'Stale selections cannot retransmit pending parcels.'); }
$GLOBALS['options']['wlp_contract_batches_v1']=$batches;WLP_Canada_Post_Client::$posts=[];WLP_Canada_Post_Client::$failSecond=true;
try { $run->invoke(null,$input);throw new LogicException('Unexpected success'); } catch (RuntimeException $e) { check(str_contains($e->getMessage(),'1 of 2 selected batches sent'),'Partial failure must report completed batch count.'); }
$saved=$GLOBALS['options']['wlp_contract_batches_v1'];
check($saved['first']['state']==='awaiting_manifest' && $saved['second']['state']==='uncertain','A real timeout must preserve sent and uncertain states without retrying.');
$posts=count(WLP_Canada_Post_Client::$posts);
WLP_Contract_Shipping::check_page_confirmations();
check(WLP_Canada_Post_Client::$polls===1,'Page load must check saved links, but never uncertain transmissions.');
WLP_Contract_Shipping::check_page_confirmations();
check(WLP_Canada_Post_Client::$polls===1,'Immediate page reloads must respect the per-batch cooldown.');
$GLOBALS['options']['wlp_manifest_page_checks']=[];
$GLOBALS['options']['wlp_contract_operation_lock']='busy';
WLP_Contract_Shipping::check_page_confirmations();
check(WLP_Canada_Post_Client::$polls===1,'Page checks must not interfere with an active operation.');
unset($GLOBALS['options']['wlp_contract_operation_lock']);
WLP_Canada_Post_Client::$confirmed=true;
WLP_Contract_Shipping::check_page_confirmations();
$saved=$GLOBALS['options']['wlp_contract_batches_v1'];
check($saved['first']['state']==='manifest_ready' && $saved['second']['state']==='uncertain','Confirmed results advance only the matching pending batch.');
check(count(WLP_Canada_Post_Client::$posts)===$posts,'Page checking must never send a carrier POST.');
WLP_Contract_Shipping::check_page_confirmations();
check(WLP_Canada_Post_Client::$polls===2,'Confirmed batches must not be polled again.');

class WP_REST_Request extends ArrayObject { public function get_json_params(): array { return $this->getArrayCopy(); } }
class WP_Error { public function __construct(public string $code, public string $message, public array $data) {} }
function rest_sanitize_boolean($value): bool { return $value === true || $value === 'true'; }
$GLOBALS['options']['wlp_contract_batches_v1']=$batches;
WLP_Canada_Post_Client::$posts=[];
WLP_Canada_Post_Client::$failSecond=true;
$ids=array_map(static fn($token) => 'wool_'.$token,$tokens);
$preview=WLP_Contract_Shipping::mcp_manifest_read(new WP_REST_Request(['operation'=>'preview_shipping_manifest','handoff_id'=>'jackson-square','label_ids'=>implode(',',$ids)]));
check($preview['selection_eligible'] && !$preview['readiness_confirmed'] && count($preview['parcels'])===5,'The Woo REST preview must show the exact eligible parcels without assuming readiness.');
check(WLP_Canada_Post_Client::$posts===[],'Woo preview must never submit.');
$command=['operation'=>'submit_shipping_manifest','label_ids'=>$ids,'handoff_id'=>'jackson-square','ready'=>true];
$rejected=WLP_Contract_Shipping::mcp_manifest_write(new WP_REST_Request(array_replace($command,['ready'=>false])));
check($rejected instanceof WP_Error && WLP_Canada_Post_Client::$posts===[],'Woo REST submission requires an affirmative readiness flag.');
$partial=WLP_Contract_Shipping::mcp_manifest_write(new WP_REST_Request($command));
check($partial['status']==='needs_review' && $partial['submitted_batch_count']===1 && count($partial['operations'])===2,'Partial Woo submissions must expose both reconciliation records.');
check(!str_contains(json_encode($partial),'example.com'),'Carrier artifact and confirmation links must stay private.');
$attempts=count(WLP_Canada_Post_Client::$posts);
$replay=WLP_Contract_Shipping::mcp_manifest_write(new WP_REST_Request($command));
check($replay instanceof WP_Error && count(WLP_Canada_Post_Client::$posts)===$attempts,'A stale selection cannot repeat a carrier POST.');
$refreshed=WLP_Contract_Shipping::mcp_manifest_write(new WP_REST_Request(['operation'=>'refresh_shipping_manifest','id'=>$partial['operations'][0]['id']]));
check($refreshed['operation']['manifests'][0]['number']==='P000000001' && str_contains($refreshed['operation']['manifests'][0]['handoff'],'Jackson Square'),'Refresh must expose confirmed carrier number and the recorded handoff.');
check(count(WLP_Canada_Post_Client::$posts)===$attempts,'Confirmation refresh must never transmit.');
echo "Multi-batch submission regressions passed.\n";
