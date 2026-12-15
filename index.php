<?php /* SPDX-License-Identifier: AGPL-3.0-or-later  * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */ ?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">

    <title>Yükleniyor...</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            -webkit-tap-highlight-color: transparent;
        }

        html,
        body {
            width: 100%;
            height: 100%;
        }

        body {
            overflow: hidden;
            background: #ffffff;
            font-family: Arial, Helvetica, sans-serif;
        }

        /* =========================================
           ANA ALAN
        ========================================= */

        .splash {
            position: fixed;
            inset: 0;
            width: 100%;
            height: 100dvh;
            min-height: 100vh;

            display: flex;
            align-items: center;
            justify-content: center;

            overflow: hidden;
            background: #ffffff;

            isolation: isolate;
        }

        /* =========================================
           ARKA PLAN
        ========================================= */

        .ambient {
            position: absolute;
            width: min(75vw, 650px);
            height: min(75vw, 650px);

            border-radius: 50%;

            background:
                radial-gradient(
                    circle,
                    rgba(0, 0, 0, 0.055) 0%,
                    rgba(0, 0, 0, 0.025) 35%,
                    rgba(0, 0, 0, 0) 70%
                );

            filter: blur(10px);

            opacity: 0;

            animation:
                ambientIn 1.8s ease forwards,
                ambientPulse 3s ease-in-out 1.8s infinite alternate;

            pointer-events: none;
        }

        /* Çok hafif merkez ışığı */
        .ambient::after {
            content: "";

            position: absolute;
            inset: 15%;

            border-radius: 50%;

            background:
                radial-gradient(
                    circle,
                    rgba(0, 0, 0, 0.035),
                    transparent 70%
                );

            filter: blur(20px);
        }

        /* =========================================
           LOGO
        ========================================= */

        .logo-container {
            position: relative;
            z-index: 10;

            width: min(300px, 68vw);

            display: flex;
            align-items: center;
            justify-content: center;

            opacity: 0;

            transform:
                translateY(24px)
                scale(.82);

            animation:
                logoEnter 1.5s
                cubic-bezier(.16, 1, .3, 1)
                .15s
                forwards;
        }

        .logo {
            width: 100%;
            height: auto;

            display: block;

            object-fit: contain;

            user-select: none;
            -webkit-user-drag: none;

            filter:
                drop-shadow(
                    0 15px 35px rgba(0, 0, 0, 0.10)
                );
        }

        /* Logo arkasındaki ışık */
        .logo-light {
            position: absolute;

            width: 130%;
            height: 130%;

            border-radius: 50%;

            background:
                radial-gradient(
                    circle,
                    rgba(0, 0, 0, 0.06) 0%,
                    rgba(0, 0, 0, 0.025) 30%,
                    transparent 70%
                );

            z-index: -1;

            opacity: 0;

            animation:
                lightAppear 1.8s ease .5s forwards;
        }

        /* =========================================
           YÜKLEME ÇİZGİSİ
        ========================================= */

        .loader-wrapper {
            position: absolute;

            bottom: max(9vh, 55px);

            left: 50%;
            transform: translateX(-50%);

            width: min(150px, 35vw);

            opacity: 0;

            animation:
                loaderAppear .7s ease 1s forwards;
        }

        .loader {
            position: relative;

            width: 100%;
            height: 3px;

            overflow: hidden;

            border-radius: 20px;

            background: #eeeeee;
        }

        .loader::after {
            content: "";

            position: absolute;

            top: 0;
            left: -100%;

            width: 100%;
            height: 100%;

            border-radius: inherit;

            background: #111111;

            animation:
                loading 1.7s
                cubic-bezier(.65, 0, .35, 1)
                1s forwards;
        }

        /* =========================================
           ALT METİN
        ========================================= */

        .loading-text {
            margin-top: 12px;

            text-align: center;

            font-size: 10px;
            letter-spacing: 3px;

            color: #999999;

            text-transform: uppercase;

            opacity: 0;

            animation:
                textAppear .8s ease 1.15s forwards;
        }

        /* =========================================
           ÖZEL ANİMASYON ELEMENTLERİ
        ========================================= */

        .special-flash {
            position: absolute;
            inset: 0;

            background: #ffffff;

            opacity: 0;

            pointer-events: none;

            z-index: 50;
        }

        .special-ring {
            position: absolute;

            left: 50%;
            top: 50%;

            width: 100px;
            height: 100px;

            transform:
                translate(-50%, -50%)
                scale(.1);

            border: 1px solid rgba(0, 0, 0, .15);

            border-radius: 50%;

            opacity: 0;

            pointer-events: none;

            z-index: 3;
        }

        .special-ring.two {
            border-color: rgba(0, 0, 0, .08);
        }

        /* =========================================
           PARÇACIKLAR
        ========================================= */

        .particle {
            position: absolute;

            width: 4px;
            height: 4px;

            border-radius: 50%;

            background: #111111;

            opacity: 0;

            pointer-events: none;

            z-index: 2;
        }

        /* =========================================
           NORMAL ANİMASYONLAR
        ========================================= */

        @keyframes logoEnter {

            0% {
                opacity: 0;

                transform:
                    translateY(24px)
                    scale(.82);

                filter: blur(12px);
            }

            55% {
                opacity: 1;

                transform:
                    translateY(-4px)
                    scale(1.035);

                filter: blur(0);
            }

            100% {
                opacity: 1;

                transform:
                    translateY(0)
                    scale(1);

                filter: blur(0);
            }
        }

        @keyframes lightAppear {

            0% {
                opacity: 0;
                transform: scale(.5);
            }

            60% {
                opacity: 1;
                transform: scale(1.08);
            }

            100% {
                opacity: .65;
                transform: scale(1);
            }
        }

        @keyframes ambientIn {

            from {
                opacity: 0;
                transform: scale(.65);
            }

            to {
                opacity: 1;
                transform: scale(1);
            }
        }

        @keyframes ambientPulse {

            from {
                transform: scale(1);
            }

            to {
                transform: scale(1.08);
            }
        }

        @keyframes loaderAppear {

            from {
                opacity: 0;
                transform: translate(-50%, 10px);
            }

            to {
                opacity: 1;
                transform: translate(-50%, 0);
            }
        }

        @keyframes loading {

            0% {
                left: -100%;
            }

            100% {
                left: 100%;
            }
        }

        @keyframes textAppear {

            from {
                opacity: 0;
                transform: translateY(5px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* =========================================
           ÖZEL ANİMASYON
        ========================================= */

        .special .logo-container {

            animation:
                specialLogo
                2.6s
                cubic-bezier(.16, 1, .3, 1)
                forwards;
        }

        .special .logo {

            animation:
                specialLogoGlow
                2.6s
                ease
                forwards;
        }

        .special .logo-light {

            animation:
                specialLight
                2.8s
                ease
                forwards;
        }

        .special .ambient {

            animation:
                specialAmbient
                2.8s
                ease
                forwards;
        }

        .special .special-flash {

            animation:
                flash
                .45s
                ease
                forwards;
        }

        .special .special-ring {

            animation:
                ringExpand
                2.2s
                cubic-bezier(.16, 1, .3, 1)
                forwards;
        }

        .special .special-ring.two {

            animation-delay: .25s;
        }

        @keyframes specialLogo {

            0% {
                opacity: 0;

                transform:
                    translateY(35px)
                    scale(.25)
                    rotate(-6deg);

                filter: blur(20px);
            }

            30% {
                opacity: 1;

                transform:
                    translateY(-10px)
                    scale(1.16)
                    rotate(2deg);

                filter: blur(0);
            }

            50% {
                transform:
                    translateY(0)
                    scale(.94)
                    rotate(0);
            }

            70% {
                transform:
                    translateY(-4px)
                    scale(1.06);
            }

            100% {
                opacity: 1;

                transform:
                    translateY(0)
                    scale(1)
                    rotate(0);
            }
        }

        @keyframes specialLogoGlow {

            0% {
                filter:
                    brightness(.4)
                    drop-shadow(0 0 0 rgba(0,0,0,0));
            }

            35% {
                filter:
                    brightness(1.7)
                    drop-shadow(
                        0 0 45px
                        rgba(0,0,0,.20)
                    );
            }

            55% {
                filter:
                    brightness(1.15)
                    drop-shadow(
                        0 0 70px
                        rgba(0,0,0,.12)
                    );
            }

            100% {
                filter:
                    brightness(1)
                    drop-shadow(
                        0 15px 35px
                        rgba(0,0,0,.10)
                    );
            }
        }

        @keyframes specialLight {

            0% {
                opacity: 0;
                transform: scale(.2);
            }

            40% {
                opacity: 1;
                transform: scale(1.5);
            }

            100% {
                opacity: .7;
                transform: scale(1);
            }
        }

        @keyframes specialAmbient {

            0% {
                opacity: 0;
                transform: scale(.2);
            }

            45% {
                opacity: 1;
                transform: scale(1.35);
            }

            100% {
                opacity: .9;
                transform: scale(1);
            }
        }

        @keyframes flash {

            0% {
                opacity: 0;
            }

            8% {
                opacity: .6;
            }

            100% {
                opacity: 0;
            }
        }

        @keyframes ringExpand {

            0% {
                opacity: 0;

                transform:
                    translate(-50%, -50%)
                    scale(.1);
            }

            12% {
                opacity: .8;
            }

            100% {
                opacity: 0;

                transform:
                    translate(-50%, -50%)
                    scale(13);
            }
        }

        /* =========================================
           MOBİL OPTİMİZASYON
        ========================================= */

        @media (max-width: 600px) {

            .logo-container {
                width: min(250px, 68vw);
            }

            .ambient {
                width: 90vw;
                height: 90vw;
            }

            .loader-wrapper {
                width: 120px;
                bottom: 8vh;
            }

            .loading-text {
                font-size: 9px;
                letter-spacing: 2.5px;
            }
        }

        @media (max-height: 600px) {

            .logo-container {
                width: min(190px, 42vw);
            }

            .loader-wrapper {
                bottom: 5vh;
            }
        }

        /* Çok küçük telefonlar */
        @media (max-width: 360px) {

            .logo-container {
                width: 190px;
            }

            .loader-wrapper {
                width: 105px;
            }
        }

        /* Kullanıcı animasyonu azaltmayı tercih ediyorsa */
        @media (prefers-reduced-motion: reduce) {

            *,
            *::before,
            *::after {
                animation-duration: .01ms !important;
                animation-iteration-count: 1 !important;
            }
        }
    </style>
</head>

<body>

<div class="splash" id="splash">

    <!-- Arka plan ambiyansı -->
    <div class="ambient"></div>

    <!-- Özel animasyon -->
    <div class="special-flash"></div>
    <div class="special-ring"></div>
    <div class="special-ring two"></div>

    <!-- Logo -->
    <div class="logo-container">

        <div class="logo-light"></div>

        <img
            class="logo"
            src="assets/img/logo.png"
            alt="Logo"
            draggable="false"
        >

    </div>

    <!-- Loading -->
    <div class="loader-wrapper">

        <div class="loader"></div>

        <div class="loading-text">
            Hazırlanıyor
        </div>

    </div>

</div>


<script>

    document.addEventListener("DOMContentLoaded", function () {

        const splash = document.getElementById("splash");

        /*
        ==========================================
        ŞANS FAKTÖRÜ

        %10 ihtimal:
        Özel animasyon

        %90 ihtimal:
        Normal animasyon
        ==========================================
        */

        const specialAnimation = Math.random() < 0.10;


        if (specialAnimation) {

            splash.classList.add("special");

            createParticles();

        }


        /*
        ==========================================
        YÖNLENDİRME

        Normal:
        3 saniye

        Özel:
        4.5 saniye
        ==========================================
        */

        const redirectTime =
            specialAnimation
                ? 4500
                : 3000;


        setTimeout(function () {

            window.location.replace("bridge.php");

        }, redirectTime);

    });



    /*
    ==========================================
    ÖZEL ANİMASYON PARÇACIKLARI
    ==========================================
    */

    function createParticles() {

        const splash =
            document.getElementById("splash");

        const particleCount =
            window.innerWidth < 600
                ? 24
                : 42;


        const centerX =
            window.innerWidth / 2;

        const centerY =
            window.innerHeight / 2;


        for (let i = 0; i < particleCount; i++) {

            const particle =
                document.createElement("div");

            particle.className =
                "particle";


            particle.style.left =
                centerX + "px";

            particle.style.top =
                centerY + "px";


            splash.appendChild(particle);


            const angle =
                Math.random() *
                Math.PI *
                2;


            const distance =
                100 +
                Math.random() * 280;


            const x =
                Math.cos(angle) *
                distance;


            const y =
                Math.sin(angle) *
                distance;


            const size =
                2 +
                Math.random() * 4;


            particle.style.width =
                size + "px";

            particle.style.height =
                size + "px";


            setTimeout(function () {

                particle.animate(

                    [
                        {
                            transform:
                                "translate(-50%, -50%) scale(0)",

                            opacity: 0
                        },

                        {
                            transform:
                                "translate(-50%, -50%) scale(1)",

                            opacity: .8
                        },

                        {
                            transform:
                                `translate(
                                    calc(-50% + ${x}px),
                                    calc(-50% + ${y}px)
                                )
                                scale(0)`,

                            opacity: 0
                        }
                    ],

                    {
                        duration:
                            1400 +
                            Math.random() * 1200,

                        delay:
                            Math.random() * 300,

                        easing:
                            "cubic-bezier(.16,1,.3,1)",

                        fill:
                            "forwards"
                    }

                );

            }, 300);

        }

    }

</script>

</body>
</html>