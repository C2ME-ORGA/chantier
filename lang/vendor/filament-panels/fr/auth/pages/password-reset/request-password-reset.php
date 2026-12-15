<?php

return [
    'form' => [
        'email' => [
            'label' => 'Adresse e-mail',
        ],

        'actions' => [
            'request' => [
                'label' => "Envoyer l'e-mail",
            ],
        ],
    ],

    'notifications' => [
        'sent' => [
            'body' => "Si votre compte n'existe pas, vous ne recevrez pas l'e-mail.",
        ],
    ],
];
