<?php

use app\Application;
use \Exception as Exception;

abstract class CityAPI {
    abstract function send(Application $application);

    static function checkApplication(Application &$application){
        global $STATUSES;
        $status = $STATUSES[$application->status];
        if(!$status->sendable){
            throw new NotSendableException("Nie mogę wysłać zgłoszenia '{$application->number}' w statusie '{$status->name}'");
        }
        if(!$application->hasRequiredImages()){
            throw new NotSendableException("Nie mogę wysłać zgłoszenia '{$application->number}' – brak wymaganych zdjęć");
        }
        if(!$application->guessSMData(true)->api){
            throw new MissingSMException("Nie mogę wysłać zgłoszenia '{$application->number}' – brak przypisanej straży miejskiej");
        }
        return true;
    }

    function formatMessage(Application &$application, $limit = 10000){
        $twig = initBareTwig();
        $user = \user\current();
        $sex = ($user)? $user->getSex(): SEXSTRINGS['?'];
        return substr($twig->render('_application.txt.twig', [
            'app' => $application,
            'config' => [
                'sex' => $sex
            ]
        ]), 0, $limit);
    }

    function formatEmail(Application &$application, bool $withUserData) {
        $twig = initBareTwig();
        $user = \user\current();
        $sex = ($user)? $user->getSex(): SEXSTRINGS['?'];
        return $twig->render('_application.email.twig', [
            'app' => $application,
            'withUserData' => $withUserData,
            'config' => [
                'sex' => $sex
            ],
            'now' => date(DT_FORMAT)
        ]);
    }

}

require(__DIR__ . '/Mail.php');
require(__DIR__ . '/MailGun.php');
require(__DIR__ . '/MailGunAlter.php');

?>