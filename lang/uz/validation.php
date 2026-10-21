<?php

return [
    'required' => ':attribute maydoni majburiy.',
    'string' => ':attribute matn bo‘lishi kerak.',
    'integer' => ':attribute butun son bo‘lishi kerak.',
    'regex' => ':attribute qiymati noto‘g‘ri.',
    'confirmed' => ':attribute tasdig‘i mos kelmadi.',
    'accepted' => ':attribute qabul qilinishi kerak.',
    'boolean' => ':attribute qiymati noto‘g‘ri.',
    'in' => ':attribute uchun tanlangan qiymat noto‘g‘ri.',
    'uuid' => 'Amaliyot identifikatori noto‘g‘ri.',
    'min' => [
        'string' => ':attribute kamida :min belgidan iborat bo‘lishi kerak.',
        'numeric' => ':attribute :min dan kam bo‘lmasligi kerak.',
    ],
    'max' => [
        'string' => ':attribute :max belgidan oshmasligi kerak.',
        'numeric' => ':attribute :max dan oshmasligi kerak.',
    ],
    'attributes' => [
        'first_name' => 'ism',
        'last_name' => 'familiya',
        'phone' => 'telefon',
        'password' => 'parol',
        'sponsor_id' => 'homiy',
        'agreement_accepted' => 'ommaviy oferta shartlari',
        'recipient_id' => 'qabul qiluvchi',
        'amount' => 'summa',
        'locale' => 'til',
        'request_id' => 'amaliyot identifikatori',
    ],
];
