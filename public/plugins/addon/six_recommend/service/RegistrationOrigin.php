<?php
namespace addon\six_recommend\service;

final class RegistrationOrigin
{
    private const COOKIE = 'six_recommend_public_invitation';
    private const CUTOFF = 'six_recommend_public_cutoff';
    private const TTL = 604800;

    public static function invitation(): ?string
    {
        $value = self::read(self::COOKIE);
        if (preg_match('/^([0-9a-f]{32}):([0-9]{16}):([0-9]{10})$/D',$value,$fields)
            && (int)$fields[2] > self::consumedAt() && (int)$fields[3] >= time()) {
            return $fields[1];
        }
        return null;
    }

    public static function remember(string $code): void
    {
        $now = max((int)(microtime(true) * 1000000), self::consumedAt()+1);
        self::write(self::COOKIE,$code.':'.$now.':'.(time()+self::TTL));
    }

    public static function finish(): void
    {
        self::write(self::CUTOFF,(string)max((int)(microtime(true) * 1000000),self::consumedAt()+1));
        self::write(self::COOKIE,'');
    }

    private static function consumedAt(): int
    {
        $request = request();
        $cached = $request->middleware(self::CUTOFF);
        if ($cached !== null) {
            return (int)$cached;
        }
        $value = self::read(self::CUTOFF);
        $cutoff = preg_match('/^[0-9]{16}$/D',$value) ? (int)$value : 0;
        $request->withMiddleware([self::CUTOFF=>$cutoff]);
        return $cutoff;
    }

    private static function read(string $name): string
    {
        $signed = request()->cookie($name);
        if (!is_string($signed) || strlen($signed)>180 || substr_count($signed,'.')!==1) {
            return '';
        }
        [$value,$signature] = explode('.',$signed,2);
        return hash_equals(hash_hmac('sha256',$name.':'.$value,AUTHCODE),$signature) ? $value : '';
    }

    private static function write(string $name,string $value): void
    {
        $expires = $value === '' ? -1 : self::TTL;
        $options = ['path'=>'/','httponly'=>true,'samesite'=>'Lax','secure'=>request()->isSsl()];
        cookie($name,$value === '' ? null : $value.'.'.hash_hmac('sha256',$name.':'.$value,AUTHCODE),$options+['expire'=>$expires]);
        if ($name === self::CUTOFF) {
            request()->withMiddleware([self::CUTOFF=>(int)$value]);
        }
    }
}
