<?php
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';require_once __DIR__.'/app/security.php';require_once __DIR__.'/app/auth.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store, max-age=0');
function profile_json(int $status,array $data): never{http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
if(!$pdo instanceof PDO)profile_json(500,['success'=>false,'message'=>'دیتابیس در دسترس نیست.']);
auth_ensure_schema($pdo);$user=auth_current_user($pdo);if(!$user)profile_json(401,['success'=>false,'message'=>'نشست کاربری معتبر نیست.']);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')profile_json(405,['success'=>false,'message'=>'درخواست نامعتبر است.']);
if(!csrf_is_valid(isset($_POST['csrf_token'])?(string)$_POST['csrf_token']:null))profile_json(403,['success'=>false,'message'=>'نشست فرم منقضی شده است؛ صفحه را تازه‌سازی کنید.']);
$companyInput=$_POST['company_name']??$_POST['name']??'';$emailInput=$_POST['email']??'';
$currentInput=$_POST['current_password']??'';$newInput=$_POST['new_password']??'';$confirmInput=$_POST['confirm_password']??'';
if(!is_string($companyInput)||!is_string($emailInput)||!is_string($currentInput)||!is_string($newInput)||!is_string($confirmInput))profile_json(422,['success'=>false,'message'=>'مقادیر ارسالی معتبر نیستند.']);
$companyName=trim($companyInput);$email=mb_strtolower(trim($emailInput),'UTF-8');
$current=$currentInput;$new=$newInput;$confirm=$confirmInput;
if($companyName===''||mb_strlen($companyName,'UTF-8')>120)profile_json(422,['success'=>false,'message'=>'نام شرکت الزامی است و حداکثر ۱۲۰ نویسه دارد.']);
if(!filter_var($email,FILTER_VALIDATE_EMAIL)||mb_strlen($email,'UTF-8')>190)profile_json(422,['success'=>false,'message'=>'ایمیل معتبر وارد کنید.']);
try{
 $check=$pdo->prepare('SELECT id FROM users WHERE email=:email AND id<>:id LIMIT 1');$check->execute(['email'=>$email,'id'=>(int)$user['id']]);if($check->fetch())profile_json(409,['success'=>false,'message'=>'این ایمیل قبلاً ثبت شده است.']);
 $params=['name'=>$companyName,'email'=>$email,'id'=>(int)$user['id']];
 $passwordChanged=false;
 if($new!==''){
  $pw=$pdo->prepare('SELECT password_hash FROM users WHERE id=:id');$pw->execute(['id'=>(int)$user['id']]);
  if(!password_verify($current,(string)$pw->fetchColumn()))profile_json(403,['success'=>false,'message'=>'رمز عبور فعلی صحیح نیست.']);
  if(strlen($new)<10||strlen($new)>1024||strlen($current)>1024||strlen($confirm)>1024)profile_json(422,['success'=>false,'message'=>'طول رمزهای عبور معتبر نیست.']);
  if($new!==$confirm)profile_json(422,['success'=>false,'message'=>'تکرار رمز عبور جدید مطابقت ندارد.']);
  $passwordChanged=true;
 }
 $pdo->beginTransaction();
 if($passwordChanged){
  $stmt=$pdo->prepare('UPDATE users SET name=:name,email=:email,password_hash=:hash,updated_at=NOW() WHERE id=:id');$stmt->execute($params+['hash'=>password_hash($new,PASSWORD_DEFAULT)]);
 }else{$stmt=$pdo->prepare('UPDATE users SET name=:name,email=:email,updated_at=NOW() WHERE id=:id');$stmt->execute($params);}
 if(($user['role']??'')!=='admin'){
  $business=$pdo->prepare('INSERT INTO business_profiles (user_id, company_name) VALUES (:id, :company_name) ON DUPLICATE KEY UPDATE company_name=VALUES(company_name), updated_at=NOW()');
  $business->execute(['id'=>(int)$user['id'],'company_name'=>$companyName]);
 }
 $pdo->commit();
 if($passwordChanged)session_regenerate_id(true);
 profile_json(200,['success'=>true,'message'=>'اطلاعات پروفایل با موفقیت ذخیره شد.']);
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();error_log('[Profile update] '.$e->getMessage());profile_json(500,['success'=>false,'message'=>'ذخیره اطلاعات انجام نشد.']);}
