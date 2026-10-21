<?php

return [
    'required' => 'Поле :attribute обязательно.',
    'string' => 'Поле :attribute должно быть строкой.',
    'integer' => 'Поле :attribute должно быть целым числом.',
    'regex' => 'Некорректное значение поля :attribute.',
    'confirmed' => 'Подтверждение поля :attribute не совпадает.',
    'accepted' => 'Необходимо принять :attribute.',
    'boolean' => 'Некорректное значение поля :attribute.',
    'in' => 'Выбранное значение :attribute недопустимо.',
    'uuid' => 'Некорректный идентификатор операции.',
    'min' => [
        'string' => 'Поле :attribute должно содержать не менее :min символов.',
        'numeric' => 'Поле :attribute должно быть не меньше :min.',
    ],
    'max' => [
        'string' => 'Поле :attribute не должно превышать :max символов.',
        'numeric' => 'Поле :attribute не должно превышать :max.',
    ],
    'attributes' => [
        'first_name' => 'имя',
        'last_name' => 'фамилия',
        'phone' => 'телефон',
        'password' => 'пароль',
        'sponsor_id' => 'спонсор',
        'agreement_accepted' => 'условия публичной оферты',
        'recipient_id' => 'получатель',
        'amount' => 'сумма',
        'locale' => 'язык',
        'request_id' => 'идентификатор операции',
    ],
];
