<!DOCTYPE html>
<html lang="en"> <!--begin::Head-->

<head>
    <link rel="icon" type="image/png" href="{{ asset('assets/img/fav.png') }}">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <title>Admin Login Page </title><!--begin::Primary Meta Tags-->
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="title" content="Admin Login">
    <meta name="author" content="ColorlibHQ">
    <meta name="description" content="Admin Login">
    <meta name="keywords" content="Admin Login"><!--end::Primary Meta Tags--><!--begin::Fonts-->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fontsource/source-sans-3@5.0.12/index.css" integrity="sha256-tXJfXfp6Ewt1ilPzLDtQnJV4hclT9XuaZUKyUvmyr+Q=" crossorigin="anonymous"><!--end::Fonts--><!--begin::Third Party Plugin(OverlayScrollbars)-->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/overlayscrollbars@2.3.0/styles/overlayscrollbars.min.css" integrity="sha256-dSokZseQNT08wYEWiz5iLI8QPlKxG+TswNRD8k35cpg=" crossorigin="anonymous"><!--end::Third Party Plugin(OverlayScrollbars)--><!--begin::Third Party Plugin(Bootstrap Icons)-->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.min.css" integrity="sha256-Qsx5lrStHZyR9REqhUF8iQt73X06c8LGIUPzpOhwRrI=" crossorigin="anonymous"><!--end::Third Party Plugin(Bootstrap Icons)--><!--begin::Required Plugin(AdminLTE)-->
    <link rel="stylesheet" href="{{ url('css/adminlte.css') }}"><!--end::Required Plugin(AdminLTE)-->
    <link rel="stylesheet" href="{{ url('css/Noraya-theme.css') }}">
</head> <!--end::Head--> <!--begin::Body-->

<body class="login-page bg-body-secondary">
<div class="login-box">
        <div class="card card-outline card-primary">
        <div class="card-header"> <a href="{{ url('/admin') }}" class="link-dark text-center link-offset-2 link-opacity-100 link-opacity-50-hover">
                    <h1 class="mb-0"> <b>Login</b>
                    </h1>
                </a> </div>
                <form action="{{ route('admin.login') }}" method="POST">
                    @csrf
                    <div class="card-body login-card-body">
                    <p class="login-box-msg">Sign in to start your session</p>
                        @if ($errors->any())
                            <div class="alert alert-danger py-2" role="alert">{{ $errors->first() }}</div>
                        @endif
                        <div class="input-group mb-1">
                            <div class="form-floating"><input  class="form-control" id="loginEmail" type="email" name="email" value="{{ old('email') }}" placeholder="Email" required> <label for="loginEmail">Email</label> </div>
                            <div class="input-group-text"> <span class="bi bi-envelope"></span> </div>
                        </div> 
                        <div class="input-group mb-1">
                            <div class="form-floating"> <input type="password" id="loginPassword" class="form-control" name="password" placeholder="Password" required> <label for="loginPassword">Password</label> </div>
                            <div class="input-group-text"> <span class="bi bi-lock-fill"></span> </div>
                        </div>  
                        
                        <div class="row">                            
                            <div class="col-4">
                                <div class="d-grid gap-2"> <button type="submit" class="btn btn-primary">Sign In</button> </div>
                            </div> <!-- /.col -->
                        </div>

                    </div>
                    
                </form>
            </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/overlayscrollbars@2.3.0/browser/overlayscrollbars.browser.es6.min.js" integrity="sha256-H2VM7BKda+v2Z4+DRy69uknwxjyDRhszjXFhsL4gD3w=" crossorigin="anonymous"></script> <!--end::Third Party Plugin(OverlayScrollbars)--><!--begin::Required Plugin(popperjs for Bootstrap 5)-->
    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" integrity="sha256-whL0tQWoY1Ku1iskqPFvmZ+CHsvmRWx/PIoEvIeWh4I=" crossorigin="anonymous"></script> <!--end::Required Plugin(popperjs for Bootstrap 5)--><!--begin::Required Plugin(Bootstrap 5)-->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.min.js" integrity="sha256-YMa+wAM6QkVyz999odX7lPRxkoYAan8suedu4k2Zur8=" crossorigin="anonymous"></script> <!--end::Required Plugin(Bootstrap 5)--><!--begin::Required Plugin(AdminLTE)-->
    <script src="{{ url('js/adminlte.js') }}"></script> <!--end::Required Plugin(AdminLTE)--><!--begin::OverlayScrollbars Configure-->
    <script>
        const SELECTOR_SIDEBAR_WRAPPER = ".sidebar-wrapper";
        const Default = {
            scrollbarTheme: "os-theme-light",
            scrollbarAutoHide: "leave",
            scrollbarClickScroll: true,
        };
        document.addEventListener("DOMContentLoaded", function() {
            const sidebarWrapper = document.querySelector(SELECTOR_SIDEBAR_WRAPPER);
            if (
                sidebarWrapper &&
                typeof OverlayScrollbarsGlobal?.OverlayScrollbars !== "undefined"
            ) {
                OverlayScrollbarsGlobal.OverlayScrollbars(sidebarWrapper, {
                    scrollbars: {
                        theme: Default.scrollbarTheme,
                        autoHide: Default.scrollbarAutoHide,
                        clickScroll: Default.scrollbarClickScroll,
                    },
                });
            }
        });
    </script> <!--end::OverlayScrollbars Configure--> <!--end::Script-->
</body><!--end::Body-->


</body> 
</html>

