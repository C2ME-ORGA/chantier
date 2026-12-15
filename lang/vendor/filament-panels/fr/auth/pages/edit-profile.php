<?php

return [
    'form' => [
        'email' => [
            'label' => 'Adresse e-mail',
        ],

        'actions' => [
            'save' => [
                'label' => 'Enregistrer les modifications',
            ],
        ],
    ],

    'notifications' => [
        'email_change_verification_sent' => [
            'title' => "Demande de modification de l'adresse e-mail envoyée",
            'body' => "Une demande de modification de votre adresse e-mail a été envoyée à :email. Veuillez vérifier votre adresse e-mail pour confirmer la modification.",
        ],

        'saved' => [
            'title' => 'Modifications enregistrées',
        ],
    ],
];
