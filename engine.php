<?php
namespace EventShare;
final class Engine {
 public static function balances(array $paid): array {
  if (!$paid) throw new \InvalidArgumentException('No participants');
  foreach ($paid as $v) if (!is_int($v)||$v<0) throw new \InvalidArgumentException('Invalid amount');
  ksort($paid,SORT_NUMERIC); $total=array_sum($paid); $n=count($paid); $q=intdiv($total,$n); $r=$total%$n; $out=[];
  foreach($paid as $id=>$v){$share=$q+($r-->0?1:0);$out[$id]=['paid'=>$v,'share'=>$share,'balance'=>$v-$share];} return $out;
 }
 public static function transfers(array $b): array {
  if(array_sum($b)!==0) throw new \InvalidArgumentException('Unbalanced');
  $greedy=function($b){$out=[];while(true){$d=array_search(min($b),$b,true);$c=array_search(max($b),$b,true);if($b[$d]>=0)break;$v=min(-$b[$d],$b[$c]);$out[]=['from'=>$d,'to'=>$c,'amount'=>$v];$b[$d]+=$v;$b[$c]-=$v;}return $out;};
  $b=array_filter($b);if(!$b)return ['method'=>'exact','transfers'=>[]];$best=$greedy($b);$nodes=0;$limit=50000;$cut=false;
  $search=function($b,$path)use(&$search,&$best,&$nodes,$limit,&$cut){if(++$nodes>$limit){$cut=true;return;} $b=array_filter($b);if(!$b){if(count($path)<count($best))$best=$path;return;}if(count($path)+max(count(array_filter($b,fn($v)=>$v<0)),count(array_filter($b,fn($v)=>$v>0)))>=count($best))return;
   foreach($b as $d=>$dv)if($dv<0)foreach($b as $c=>$cv)if($cv>0){$v=min(-$dv,$cv);$next=$b;$next[$d]+=$v;$next[$c]-=$v;$search($next,[...$path,['from'=>$d,'to'=>$c,'amount'=>$v]]);if($cut)return;}
  };if(count($b)<=10)$search($b,[]);else $cut=true;return ['method'=>$cut?'bounded':'exact','transfers'=>$best];
 }
 public static function mileage(int $meters,int $rate):int {if($meters<0||$meters>100000000||$rate<0||$rate>10000)throw new \InvalidArgumentException('Invalid mileage');return intdiv($meters*$rate+500,1000);}
}
