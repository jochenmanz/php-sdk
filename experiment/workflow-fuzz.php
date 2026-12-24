<?php
declare(strict_types=1);
// php workflow-fuzz.php <project> <from> <to> <style>: prints one hash per seed over every action, result and observation.
// The harness of #43. New is only the style: yield (as in #43), fiber (await() in a helper function), or mixed (each
// turn takes the other style than the one before, so each style replays what the other has recorded).
use Dapr\Workflow\Internal\Action as A; use Dapr\Workflow\Internal\History as H;
use Dapr\Workflow\Internal\Replay\OrchestrationExecutor; use Dapr\Workflow\{WorkflowContext, RetryPolicy, FailureDetails};
[, $root, $from, $to, $style] = $argv; require "$root/vendor/autoload.php";
final class Boom extends RuntimeException {}
$stats=[];
function at(int $s): DateTimeImmutable { return new DateTimeImmutable('@'.(1_800_000_000+$s)); }
function dump(mixed $v): string {
  if ($v instanceof Throwable) return (new ReflectionClass($v))->getShortName().":".$v->getMessage();
  if ($v instanceof DateTimeInterface) return $v->format('U.u');
  if ($v instanceof UnitEnum) return $v->name;
  if (is_array($v)) { $o=[]; foreach($v as $k=>$x)$o[]="$k=>".dump($x); return '['.implode(',',$o).']'; }
  if (is_object($v)) { $o=[]; $r=new ReflectionObject($v); foreach($r->getProperties() as $p){ if(in_array($p->getName(),['stackTrace','resultType'],true)||$p->isStatic()||!$p->isInitialized($v))continue; $o[]=$p->getName().'='.dump($p->getValue($v)); } return (new ReflectionClass($v))->getShortName()."{".implode(',',$o).'}'; }
  return var_export($v,true);
}
for ($seed=(int)$from; $seed<(int)$to; $seed++) {
  $rng = new Random\Randomizer(new Random\Engine\Mt19937($seed));
  $n = static fn(int $a,int $b): int => $rng->getInt($a,$b);
  // program: a fixed list of steps, decided before the first turn
  $leaf = static function() use ($n): array {
    $retry = $n(0,2)===0 ? [$n(1,4), $n(0,3000), $n(0,3)===0?$n(1,8):null, $n(0,3)===0] : null;
    return match($n(0,6)) {
      0,1 => ['act','A'.$n(1,3),$retry, $n(0,4)===0?'other':null],
      2 => ['child','C'.$n(1,2),$retry, $n(0,3)===0?'fixed-'.$n(1,2):null],
      3 => ['timer',$n(0,50)/10],
      4,5 => ['event',['go','Go','stop'][$n(0,2)],$n(0,2)===0?null:$n(0,30)],
      default => ['act','A'.$n(1,3),null,null],
    };
  };
  $tree = static function(int $d) use (&$tree,$leaf,$n): array {
    if ($d===0||$n(0,2)>0) return $leaf();
    return [$n(0,1)?'all':'any', array_map(static fn()=>$tree($d-1), range(1,$n(1,4)))];
  };
  $steps=[]; for($i=0,$c=$n(1,6);$i<$c;$i++) $steps[] = match($n(0,11)) { 0=>['patch','p'.$n(1,2)],1=>['start','W',$n(0,1)?null:'i'.$n(1,2)],2=>['status',$n(1,9)],3=>['rand',$n(1,2)],4=>['keep',$tree(1)],5=>['yieldkept'], default=>['yield',$tree(2),$n(0,3)>0] };
  $end = $n(0,9)===0 ? ($n(0,1)?'again':'throw') : ($n(0,7)===0?'finally':'return');
  $usesPatch=array_any($steps,static fn($s)=>$s[0]==='patch'); $version = !$usesPatch && $n(0,4)===0 ? 'v1':null;
  $obs=[];
  $build = static function(WorkflowContext $c,array $t) use (&$build) {
    $policy = static fn(?array $r)=> $r===null?null:new RetryPolicy(maxAttempts:$r[0],firstRetryInterval:$r[1],retryTimeout:$r[2]===null?null:$r[2]*1000,handle:$r[3]?static fn($f)=>$f->errorType!=='Fatal':null);
    return match($t[0]) {
      'act'=>$c->callActivity($t[1],['x'=>1],$policy($t[2]),$t[3]),
      'child'=>$c->callChildWorkflow($t[1],7,instanceId:$t[3],retryPolicy:$policy($t[2])),
      'timer'=>$c->createTimer($t[1]), 'event'=>$c->waitForExternalEvent($t[1],$t[2]),
      'all'=>$c->whenAll(array_map(static fn($x)=>$build($c,$x),$t[1])), 'any'=>$c->whenAny(array_map(static fn($x)=>$build($c,$x),$t[1])),
    };
  };
  $flow = static function(WorkflowContext $c) use ($steps,$end,$build,&$obs): Generator {
    $kept=null;
    try {
      foreach($steps as $i=>$s) { $r=null;
        try { switch($s[0]) {
          case 'patch': $r=$c->isPatched($s[1]); break;
          case 'start': $r=$c->scheduleNewWorkflow($s[1],5,instanceId:$s[2]); break;
          case 'status': $c->setCustomStatus($s[1]); break;
          case 'rand': $r=$c->getRandomId('p',$s[1]); break;
          case 'keep': $kept=$build($c,$s[1]); break;
          case 'yieldkept': if($kept!==null)$r=yield $kept; break;
          default: $r=yield $build($c,$s[1]);
        } } catch (LogicException $e) { throw $e; } catch (Exception $e) { $r=$e; }
        $obs[]=[$i,$r instanceof Dapr\Workflow\Task?'task '.$r->type.$r->taskId:$r,$c->getCurrentDateTime(),$c->isReplaying(),$c->getCustomStatus()];
      }
      if($end==='again') $c->continueAsNew('next');
      if($end==='throw') throw new Boom('end');
      return $i;
    } finally { if($end==='finally'){ $c->callActivity('Cleanup',1); $obs[]='f'; } }
  };
  $fiberFlow = static function(WorkflowContext $c) use ($steps,$end,$build,&$obs): int {
    $wait = static fn(Dapr\Workflow\Task $t): mixed => $t->await();
    $kept=null;
    try {
      foreach($steps as $i=>$s) { $r=null;
        try { switch($s[0]) {
          case 'patch': $r=$c->isPatched($s[1]); break;
          case 'start': $r=$c->scheduleNewWorkflow($s[1],5,instanceId:$s[2]); break;
          case 'status': $c->setCustomStatus($s[1]); break;
          case 'rand': $r=$c->getRandomId('p',$s[1]); break;
          case 'keep': $kept=$build($c,$s[1]); break;
          case 'yieldkept': if($kept!==null)$r=$wait($kept); break;
          default: $r=$wait($build($c,$s[1]));
        } } catch (LogicException $e) { throw $e; } catch (Exception $e) { $r=$e; }
        $obs[]=[$i,$r instanceof Dapr\Workflow\Task?'task '.$r->type.$r->taskId:$r,$c->getCurrentDateTime(),$c->isReplaying(),$c->getCustomStatus()];
      }
      if($end==='again') $c->continueAsNew('next');
      if($end==='throw') throw new Boom('end');
      return $i;
    } finally { if($end==='finally'){ $c->callActivity('Cleanup',1); $obs[]='f'; } }
  };
  $runs=0;
  $styled=static function() use ($style,$flow,$fiberFlow,&$runs) { return match($style) { 'yield'=>$flow, 'fiber'=>$fiberFlow, 'mixed'=>intdiv($runs+++1,2)%2===0?$flow:$fiberFlow }; };
  $x = new OrchestrationExecutor('inst','exec'.$n(0,1),$version);
  $past=[]; $clock=0; $log=[]; $open=[]; $suspended=false;
  $new=[new H\HistoryEvent(new H\WorkflowStarted(),at(0)), new H\HistoryEvent(new H\ExecutionStarted('W',1,null),at(0))];
  for($turn=0;$turn<14;$turn++) {
    foreach([$past===[]?false:true, false] as $k=>$isReplayCheck) {
      if($k===0&&!$isReplayCheck) continue;
      $obs=[]; $in=$isReplayCheck?[]:$new;
      try { $r=$x->execute($styled(),null,$past,$in); $log[]=dump([$r->actions,$r->customStatus]); }
      catch(Throwable $t){ $r=$x->failed($t); $log[]=dump([$t,$r->actions]); }
      $log[]=dump($obs).dump($x->version());
    }
    foreach($r->actions as $id=>$a) $stats[$a::class]=($stats[$a::class]??0)+1;
    $past=[...$past,...$new]; $done=false; $break=$n(0,60)===0;
    foreach($r->actions as $id=>$a) {
      $e=match(true) {
        $a instanceof A\ScheduleTask=>new H\TaskScheduled($id,$break?'Renamed':$a->name,$n(0,3)===0?'rec-'.$id:$a->taskExecutionId),
        $a instanceof A\CreateChildWorkflow=>new H\ChildWorkflowCreated($id,$a->name),
        $a instanceof A\StartIndependentWorkflow=>new H\IndependentWorkflowStarted($id,'got-'.$id),
        $a instanceof A\CompleteOrchestration,$a instanceof A\FailOrchestration,$a instanceof A\ContinueAsNew,$a instanceof A\TerminateOrchestration=>null,
        $a instanceof A\PostponeContinueAsNew=>new H\TimerCreated($id,A\PostponeContinueAsNew::NAME),$a instanceof A\CreateActivityRetryTimer=>new H\TimerCreated($id,'activityRetry'),$a instanceof A\CreateChildWorkflowRetryTimer=>new H\TimerCreated($id,'childWorkflowRetry'),$a instanceof A\CreateEventTimeout=>new H\TimerCreated($id,'externalEvent:'.mb_strtolower($a->eventName)),default=>new H\TimerCreated($id,'createTimer'),
      };
      if($e===null){$done=true;continue;}
      $past[]=new H\HistoryEvent($e,at($clock));
      if(!$a instanceof A\StartIndependentWorkflow)$open[$id]=$e;
    }
    if($done)break;
    $clock+=$n(1,4); $new=[new H\HistoryEvent(new H\WorkflowStarted($r->actions!==[]&&$usesPatch&&$turn===0?$x->version()->patches:[]),at($clock))];
    $ids=array_keys($open); if($ids!==[]) $ids=$rng->shuffleArray($ids);
    foreach(array_slice($ids,0,$n(0,3)) as $id) {
      $isTimer=$open[$id] instanceof H\TimerCreated; unset($open[$id]);
      $new[]=new H\HistoryEvent(!$isTimer&&$n(0,1)?new H\Failed($id,new FailureDetails($n(0,4)===0?'Fatal':'Err','m'.$id,isNonRetriable:$n(0,9)===0)):new H\Completed($id,$isTimer?null:"r$id"),at($clock));
    }
    while($n(0,2)===0) $new[]=new H\HistoryEvent(new H\EventRaised(['GO','go','stop'][$n(0,2)],$n(1,99)),at($clock));
    if($suspended?$n(0,1)===0:$n(0,15)===0){ $new[]=new H\HistoryEvent($suspended?new H\ExecutionResumed():new H\ExecutionSuspended()); $suspended=!$suspended; }
    if($n(0,60)===0) $new[]=new H\HistoryEvent(new H\ExecutionTerminated('bye'));
    if($n(0,3)===0) $new=[$new[0],...$rng->shuffleArray(array_slice($new,1))];
  }
  echo $seed,' ',hash("xxh128",str_replace(["Dapr\\\\Workflow\\\\Runtime\\\\","Dapr\\Workflow\\Runtime\\"],["Dapr\\\\Workflow\\\\","Dapr\\Workflow\\"],implode("\n",$log))),"\n";
  if(getenv('SHOW')) fwrite(STDERR,implode("\n",$log)."\n");
}
ksort($stats); fwrite(STDERR,json_encode($stats)."\n");
