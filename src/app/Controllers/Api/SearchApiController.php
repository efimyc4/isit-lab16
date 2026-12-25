<?php
declare(strict_types=1);
namespace App\Controllers\Api;
use App\Core\{Search,Database,Events};
use PDO;
final class SearchApiController {
 public function index(): void {
  $user=require_auth(); $errors=[];
  foreach(['q','status','discipline_id','limit','offset'] as $key)
   if(isset($_GET[$key])&&!is_string($_GET[$key])) $errors[$key]='Нужна строка';
  $q=is_string($_GET['q']??null)?trim($_GET['q']):'';
  if($q===''||mb_strlen($q)>200) $errors['q']='Введите от 1 до 200 символов';
  $status=is_string($_GET['status']??null)?$_GET['status']:'';
  if($status!==''&&!in_array($status,['present','absent','late','excused'],true)) $errors['status']='Неизвестный статус';
  $values=['discipline_id'=>null,'limit'=>10,'offset'=>0];
  foreach($values as $key=>$default) if(isset($_GET[$key])){
   $v=filter_var($_GET[$key],FILTER_VALIDATE_INT,['options'=>['min_range'=>$key==='offset'?0:1,'max_range'=>$key==='limit'?100:2147483647]]);
   if($v===false) $errors[$key]='Недопустимое число'; else $values[$key]=$v;
  }
  if($values['offset']+$values['limit']>10000) $errors['offset']='Страница выходит за предел 10000';
  if($errors) json_error('Ошибка проверки данных',422,$errors);
  $scope=$user['role']==='student'?['student_id'=>$user['student_id']]:($user['role']==='teacher'?['teacher_id'=>$user['teacher_id']]:[]);
  $started=microtime(true);$found=null;
  if(($_SERVER['HTTP_X_SEARCH_MODE']??'')!=='postgres'&&config('search')['enabled']) {
   try {$found=['engine'=>'opensearch']+Search::search($q,$status,$values['discipline_id'],$values['limit'],$values['offset'],$scope);}
   catch(\RuntimeException $e){if($e->getCode()!==503) throw $e; error_log('OpenSearch недоступен, использую PostgreSQL');}
  }
  $found??=self::postgres($q,$status,$values['discipline_id'],$values['limit'],$values['offset'],$scope);
  $ms=round((microtime(true)-$started)*1000,2);
  Events::log('search','Выполнил поиск',['details'=>['q'=>$q,'found'=>$found['total'],'took_ms'=>$ms,'engine'=>$found['engine'],'status'=>$status,'discipline_id'=>$values['discipline_id']]]);
  header('X-Search-Engine: '.$found['engine']);header('X-Total-Count: '.$found['total']);
  json_response(['query'=>$q,'took_ms'=>$ms,'message'=>$found['total']===0?'Ничего не найдено. Попробуйте другие слова или уберите фильтры.':null]+$found);
 }
 public static function postgres(string $q,string $status='',?int $disciplineId=null,int $limit=10,int $offset=0,array $scope=[]): array {
  $where=['t.student_name ILIKE :q'];$params=['q'=>'%'.strtr($q,['\\'=>'\\\\','%'=>'\\%','_'=>'\\_']).'%'];
  foreach($scope as $key=>$value){$where[]="t.$key = :$key";$params[$key]=$value;}
  if($status!==''){$where[]='t.status=:status';$params['status']=$status;}
  if($disciplineId!==null){$where[]='t.discipline_id=:discipline_id';$params['discipline_id']=$disciplineId;}
  $sql=' WHERE '.implode(' AND ',$where);$db=Database::connection();
  $count=$db->prepare('SELECT count(*) FROM attendance_search t'.$sql);$count->execute($params);
  $stmt=$db->prepare(Search::SELECT.$sql.' ORDER BY t.id LIMIT :limit OFFSET :offset');
  foreach($params as $key=>$value) $stmt->bindValue($key,$value,is_int($value)?PDO::PARAM_INT:PDO::PARAM_STR);
  $stmt->bindValue('limit',$limit,PDO::PARAM_INT);$stmt->bindValue('offset',$offset,PDO::PARAM_INT);$stmt->execute();
  $rows=array_map(fn($r)=>Search::formatHit(['_source'=>Search::document($r)]),$stmt->fetchAll());
  return ['engine'=>'postgres','total'=>(int)$count->fetchColumn(),'results'=>$rows];
 }
}
