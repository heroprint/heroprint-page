<?php
declare(strict_types=1);
function hp_client_get(PDO $db,int $id):array{
 $q=$db->prepare('SELECT * FROM hp_client_accounts WHERE id=?');$q->execute([$id]);$c=$q->fetch();if(!$c)throw new InvalidArgumentException('Kunde nicht gefunden.');return $c;
}
function hp_client_create(PDO $db,string $name,string $email,string $phone,?array $address=null):int{
 if(trim($name)===''||strlen($name)>480||strlen($email)>254||($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL)))throw new InvalidArgumentException('Kundendaten prüfen.');
 if(strlen($phone)>80||!preg_match('~^[0-9+()./ -]*$~D',$phone))throw new InvalidArgumentException('Telefonnummer prüfen.');
 $db->prepare('INSERT INTO hp_client_accounts(display_name,email,phone,address) VALUES (?,?,?,?)')->execute([$name,$email,$phone,$address?json_encode($address,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE):null]);return (int)$db->lastInsertId();
}
function hp_client_number(int $id):string{return sprintf('KD-%05d',$id);}
function hp_client_website(PDO $db,string $name,string $email,string $phone):int{
 // Match only a unique existing identity, never choose between shared email addresses.
 $q=$db->prepare('SELECT id FROM hp_client_accounts WHERE LOWER(email)=LOWER(?) AND LOWER(display_name)=LOWER(?) LIMIT 2');$q->execute([$email,$name]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);if(count($ids)===1)return (int)$ids[0];return hp_client_create($db,$name,$email,$phone);
}
