<?php

namespace App\GraphQL\Mutations;

use GraphQL\Error\Error;
use Illuminate\Support\Facades\Validator;

trait ValidatesUsers
{
    private function validate(array $data, array $rules): array
    {
        $validator = Validator::make($data, $rules, [
            'username.required' => 'Username wajib diisi.',
            'username.max' => 'Username terlalu panjang.',
            'username.alpha_dash' => 'Username hanya boleh berisi huruf, angka, - dan _.',
            'username.unique' => 'Username sudah dipakai.',
            'email.email' => 'Alamat email tidak valid.',
            'email.unique' => 'Email sudah dipakai.',
            'password.min' => 'Password minimal 8 karakter.',
            'passwordConfirmation.same' => 'Konfirmasi password tidak sama.',
        ]);
        if ($validator->fails()) {
            throw new Error($validator->errors()->first());
        }

        return $validator->validated();
    }
}
