<?php
require __DIR__ . '/config.php';

$page = $_GET['page'] ?? 'home';
$allowed = ['home','product','search','cart','login','register','logout','checkout','track','account',
            'admin-login','admin','admin-logout'];
if (!in_array($page, $allowed, true)) $page = 'home';
$error = '';

/* Customer actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'register') {
        $name = trim($_POST['name'] ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));
        $phone = trim($_POST['phone'] ?? '');
        $password = $_POST['password'] ?? '';
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            $error = 'Enter a name, valid email and password of at least 8 characters.';
            $page = 'register';
        } else {
            try {
                $q=$pdo->prepare("INSERT INTO users(name,email,contactno,password) VALUES(?,?,?,?)");
                $q->execute([$name,$email,$phone,password_hash($password,PASSWORD_DEFAULT)]);
                flash('Account created. Please sign in.');
                header('Location: ?page=login'); exit;
            } catch (PDOException $e) {
                $error = 'That email address is already registered.';
                $page = 'register';
            }
        }
    }

    if ($action === 'login') {
        $q=$pdo->prepare("SELECT id,name,email,password FROM users WHERE email=? AND is_active=1");
        $q->execute([strtolower(trim($_POST['email'] ?? ''))]);
        $u=$q->fetch();
        $ok=$u && password_verify($_POST['password'] ?? '',$u['password']);
        $log=$pdo->prepare("INSERT INTO userlog(userEmail,userip,status) VALUES(?,?,?)");
        $log->execute([$_POST['email'] ?? '',$_SERVER['REMOTE_ADDR'] ?? '',$ok?1:0]);
        if ($ok) {
            session_regenerate_id(true);
            $_SESSION['user_id']=$u['id']; $_SESSION['user_name']=$u['name'];
            flash('Welcome back, '.$u['name'].'.');
            header('Location: ?page=home'); exit;
        }
        $error='Invalid email or password.'; $page='login';
    }

    if ($action === 'add-cart') {
        $id=(int)($_POST['product_id'] ?? 0); $qty=max(1,min(10,(int)($_POST['quantity'] ?? 1)));
        $q=$pdo->prepare("SELECT id,stock FROM products WHERE id=? AND is_active=1");
        $q->execute([$id]); $p=$q->fetch();
        if ($p && $p['stock']>0) {
            $_SESSION['cart'][$id]=min((int)$p['stock'],($_SESSION['cart'][$id]??0)+$qty);
            flash('Product added to your cart.');
        } else flash('Product is unavailable.','error');
        header('Location: ?page=cart'); exit;
    }

    if ($action === 'update-cart') {
        foreach (($_POST['qty'] ?? []) as $id=>$qty) {
            $id=(int)$id; $qty=max(0,min(10,(int)$qty));
            if ($qty===0) unset($_SESSION['cart'][$id]);
            else {
                $q=$pdo->prepare("SELECT stock FROM products WHERE id=?"); $q->execute([$id]);
                $stock=(int)($q->fetchColumn() ?: 0);
                if ($stock>0) $_SESSION['cart'][$id]=min($qty,$stock); else unset($_SESSION['cart'][$id]);
            }
        }
        flash('Cart updated.'); header('Location: ?page=cart'); exit;
    }

    if ($action === 'checkout-cod') {
        require_user(); $cart=$_SESSION['cart']??[];
        if (!$cart) { flash('Your cart is empty.','error'); header('Location: ?page=cart'); exit; }
        $shipping=['shipping_name'=>trim($_POST['shipping_name']??''),'phone'=>trim($_POST['phone']??''),'address'=>trim($_POST['address']??'')];
        if (!$shipping['shipping_name']||!$shipping['phone']||!$shipping['address']) { $error='Complete all shipping details.'; $page='checkout'; }
        else { $pdo->beginTransaction(); try {
            $items=[]; $total=0;
            foreach ($cart as $id=>$qty) { $q=$pdo->prepare('SELECT id,productName,productPrice,stock FROM products WHERE id=? AND is_active=1 FOR UPDATE'); $q->execute([(int)$id]); $p=$q->fetch(); if (!$p||$p['stock']<$qty) throw new Exception('Stock changed. Please update your cart.'); $items[]=['p'=>$p,'qty'=>$qty]; $total+=$p['productPrice']*$qty; }
            $q=$pdo->prepare('INSERT INTO orders(user_id,shipping_name,shipping_phone,shipping_address,total_amount,payment_method,status,payment_status) VALUES(?,?,?,?,?,?,?,?)'); $q->execute([$_SESSION['user_id'],$shipping['shipping_name'],$shipping['phone'],$shipping['address'],$total,'Cash on Delivery','Placed','Pending']); $orderId=(int)$pdo->lastInsertId();
            foreach ($items as $item) { $p=$item['p']; $qty=$item['qty']; $q=$pdo->prepare('INSERT INTO order_items(order_id,product_id,product_name,unit_price,quantity) VALUES(?,?,?,?,?)'); $q->execute([$orderId,$p['id'],$p['productName'],$p['productPrice'],$qty]); $q=$pdo->prepare('UPDATE products SET stock=stock-? WHERE id=?'); $q->execute([$qty,$p['id']]); }
            $q=$pdo->prepare('INSERT INTO ordertrackhistory(order_id,status,note) VALUES(?,?,?)'); $q->execute([$orderId,'Placed','Order placed. Payment due on delivery (COD).']); $pdo->commit(); unset($_SESSION['cart']); flash("Order #{$orderId} placed successfully. Payment mode: Cash on Delivery."); header('Location: ?page=track&id='.$orderId); exit;
        } catch (Throwable $e) { $pdo->rollBack(); $error=$e->getMessage(); $page='checkout'; } }
    }
    if ($action === 'create-razorpay-order') {
        require_user(); try {
            $shipping=['shipping_name'=>trim($_POST['shipping_name']??''),'phone'=>trim($_POST['phone']??''),'address'=>trim($_POST['address']??'')];
            if (!$shipping['shipping_name']||!$shipping['phone']||!$shipping['address']) throw new RuntimeException('Complete all shipping details before payment.');
            $total=current_cart_total($pdo); if ($total<=0) throw new RuntimeException('Your cart is empty.');
            $rp=razorpay_request('POST','orders',['amount'=>(int)round($total*100),'currency'=>'INR','receipt'=>'cm_'.bin2hex(random_bytes(8)),'notes'=>['project'=>'Cric-Mart demo','customer_id'=>(string)$_SESSION['user_id']]]);
            $_SESSION['pending_razorpay']=['order_id'=>$rp['id'],'amount'=>(int)round($total*100),'shipping'=>$shipping,'created_at'=>time()];
            json_response(['ok'=>true,'key'=>RAZORPAY_KEY_ID,'order_id'=>$rp['id'],'amount'=>$rp['amount'],'currency'=>$rp['currency'],'name'=>'Cric-Mart','description'=>'Cricket accessories order']);
        } catch (Throwable $e) { json_response(['ok'=>false,'message'=>$e->getMessage()],400); }
    }
    if ($action === 'verify-razorpay-payment') {
        require_user(); try {
            $pending=$_SESSION['pending_razorpay']??null; $rpOrderId=trim($_POST['razorpay_order_id']??''); $rpPaymentId=trim($_POST['razorpay_payment_id']??''); $rpSignature=trim($_POST['razorpay_signature']??'');
            if (!$pending||time()-(int)$pending['created_at']>1800||!hash_equals($pending['order_id'],$rpOrderId)) throw new RuntimeException('Payment session expired or order reference mismatch. Please retry.');
            $expected=hash_hmac('sha256',$rpOrderId.'|'.$rpPaymentId,RAZORPAY_KEY_SECRET);
            if (!$rpPaymentId||!$rpSignature||!hash_equals($expected,$rpSignature)) throw new RuntimeException('Payment signature verification failed. This order will not be marked paid.');
            $orderId=create_paid_order($pdo,(int)$_SESSION['user_id'],$pending['shipping'],$rpOrderId,$rpPaymentId,$rpSignature); json_response(['ok'=>true,'redirect'=>'?page=track&id='.$orderId]);
        } catch (Throwable $e) { json_response(['ok'=>false,'message'=>$e->getMessage()],400); }
    }

    if ($action === 'admin-login') {
        $q=$pdo->prepare("SELECT id,email,password FROM admin WHERE email=?");
        $q->execute([strtolower(trim($_POST['email'] ?? ''))]); $a=$q->fetch();
        if ($a && password_verify($_POST['password'] ?? '',$a['password'])) {
            session_regenerate_id(true); $_SESSION['admin_id']=$a['id'];
            header('Location: ?page=admin'); exit;
        }
        $error='Invalid administrator credentials.'; $page='admin-login';
    }

    if ($action === 'save-product') {
        require_admin();
        $id=(int)($_POST['id'] ?? 0); $name=trim($_POST['name'] ?? '');
        $category=(int)($_POST['category_id'] ?? 0); $price=(float)($_POST['price'] ?? 0);
        $stock=(int)($_POST['stock'] ?? 0); $description=trim($_POST['description'] ?? '');
        if ($name && $category && $price>0 && $stock>=0) {
            if ($id) {
                $q=$pdo->prepare("UPDATE products SET productName=?,category_id=?,productPrice=?,stock=?,productDescription=? WHERE id=?");
                $q->execute([$name,$category,$price,$stock,$description,$id]);
            } else {
                $q=$pdo->prepare("INSERT INTO products(productName,category_id,productPrice,stock,productDescription) VALUES(?,?,?,?,?)");
                $q->execute([$name,$category,$price,$stock,$description]);
            }
            flash('Product saved.'); header('Location: ?page=admin'); exit;
        }
        $error='Check product name, category, price and stock.'; $page='admin';
    }

    if ($action === 'update-order') {
    require_admin();

    $id = (int)($_POST['order_id'] ?? 0);
    $status = $_POST['status'] ?? 'Placed';
    $valid = ['Placed','Confirmed','Packed','Shipped','Delivered','Cancelled'];

    if ($id > 0 && in_array($status, $valid, true)) {
        try {
            $pdo->beginTransaction();

            $q = $pdo->prepare("SELECT status FROM orders WHERE id=? FOR UPDATE");
            $q->execute([$id]);
            $order = $q->fetch();

            if (!$order) {
                throw new Exception('Order not found.');
            }

            $oldStatus = $order['status'];

            if ($oldStatus === 'Cancelled' && $status !== 'Cancelled') {
                throw new Exception('A cancelled order cannot be reactivated.');
            }

            if ($status === 'Cancelled' && $oldStatus !== 'Cancelled') {
                $q = $pdo->prepare("SELECT product_id, quantity FROM order_items WHERE order_id=?");
                $q->execute([$id]);
                $items = $q->fetchAll();

                foreach ($items as $item) {
                    $q = $pdo->prepare("UPDATE products SET stock=stock+? WHERE id=?");
                    $q->execute([(int)$item['quantity'], (int)$item['product_id']]);
                }
            }

            $q = $pdo->prepare("UPDATE orders SET status=? WHERE id=?");
            $q->execute([$status, $id]);

            $q = $pdo->prepare("INSERT INTO ordertrackhistory(order_id,status,note) VALUES(?,?,?)");

            $note = ($status === 'Cancelled' && $oldStatus !== 'Cancelled')
                ? 'Order cancelled by administrator. Stock restored.'
                : 'Status updated by administrator.';

            $q->execute([$id, $status, $note]);

            $pdo->commit();
            flash('Order status updated.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('Could not update order: ' . $e->getMessage(), 'error');
        }
    }

    header('Location: ?page=admin');
    exit;
}
}

if ($page==='logout') { unset($_SESSION['user_id'],$_SESSION['user_name']); session_regenerate_id(true); header('Location: ?page=home'); exit; }
if ($page==='admin-logout') { unset($_SESSION['admin_id']); session_regenerate_id(true); header('Location: ?page=home'); exit; }

/* Data for views */
$categories=$pdo->query("SELECT id,name FROM category ORDER BY name")->fetchAll();
$products=[]; $product=null; $order=null; $cartRows=[]; $cartTotal=0;
if ($page==='home') $products=$pdo->query("SELECT p.*,c.name category FROM products p JOIN category c ON c.id=p.category_id WHERE p.is_active=1 ORDER BY p.id DESC")->fetchAll();
if ($page==='search') {
    $term='%'.trim($_GET['q'] ?? '').'%';
    $q=$pdo->prepare("SELECT p.*,c.name category FROM products p JOIN category c ON c.id=p.category_id WHERE p.is_active=1 AND (p.productName LIKE ? OR p.productDescription LIKE ? OR c.name LIKE ?) ORDER BY p.productName");
    $q->execute([$term,$term,$term]); $products=$q->fetchAll();
}
if ($page==='product') {
    $q=$pdo->prepare("SELECT p.*,c.name category FROM products p JOIN category c ON c.id=p.category_id WHERE p.id=? AND p.is_active=1");
    $q->execute([(int)($_GET['id'] ?? 0)]); $product=$q->fetch();
}
if ($page==='cart' || $page==='checkout') {
    foreach (($_SESSION['cart'] ?? []) as $id=>$qty) {
        $q=$pdo->prepare("SELECT p.*,c.name category FROM products p JOIN category c ON c.id=p.category_id WHERE p.id=? AND p.is_active=1");
        $q->execute([(int)$id]); $p=$q->fetch();
        if ($p) { $p['qty']=$qty; $p['subtotal']=$p['productPrice']*$qty; $cartRows[]=$p; $cartTotal += $p['subtotal']; }
    }
}
if ($page==='account') {
    require_user();
    $q=$pdo->prepare("SELECT * FROM orders WHERE user_id=? ORDER BY id DESC"); $q->execute([$_SESSION['user_id']]); $orders=$q->fetchAll();
}
if ($page==='track') {
    $id=(int)($_GET['id'] ?? 0);
    if (logged_in()) {
        $q=$pdo->prepare("SELECT * FROM orders WHERE id=? AND user_id=?"); $q->execute([$id,$_SESSION['user_id']]); $order=$q->fetch();
    } elseif (isset($_GET['email'])) {
        $q=$pdo->prepare("SELECT * FROM orders WHERE id=? AND shipping_email=?"); $q->execute([$id,$_GET['email']]); $order=$q->fetch();
    }
    if ($order) { $q=$pdo->prepare("SELECT * FROM ordertrackhistory WHERE order_id=? ORDER BY created_at"); $q->execute([$id]); $history=$q->fetchAll(); }
}
if ($page==='admin') {
    require_admin();
    $products=$pdo->query("SELECT p.*,c.name category FROM products p JOIN category c ON c.id=p.category_id ORDER BY p.id DESC")->fetchAll();
    $orders=$pdo->query("SELECT o.*,u.name customer FROM orders o JOIN users u ON u.id=o.user_id ORDER BY o.id DESC LIMIT 30")->fetchAll();
}
$flash=$_SESSION['flash'] ?? null; unset($_SESSION['flash']);
function product_icon(string $category): string {
    $s=strtolower($category);
    if(str_contains($s,'bat')) return '🏏';
    if(str_contains($s,'protect') || str_contains($s,'pad')) return '🛡️';
    if(str_contains($s,'shoe') || str_contains($s,'foot')) return '👟';
    if(str_contains($s,'cloth')) return '👕';
    if(str_contains($s,'train')) return '🎯';
    return '🏏';
}
function product_image(string $name): ?string {
    $n=strtolower($name);
    $images=[
        'english willow cricket bat'=>'cricket-bat.webp',
        'leather cricket ball'=>'leather-ball.webp',
        'batting leg guards'=>'batting-pads.webp',
        'cricket batting gloves'=>'batting-gloves.webp',
        'premium cricket kit bag'=>'kit-bag.webp',
        'cricket helmet with grille'=>'cricket-helmet.webp',
    ];
    return $images[$n] ?? null;
}
function product_visual(array $p, string $class='product-art'): string {
    $image=product_image((string)$p['productName']);
    if ($image) return '<div class="'.h($class).'"><img src="assets/products/'.h($image).'" alt="'.h($p['productName']).'" loading="lazy"></div>';
    return '<div class="'.h($class).'">'.product_icon((string)$p['category']).'</div>';
}
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=h(ucfirst($page))?> | Cric-Mart</title><link rel="stylesheet" href="assets/style.css">
</head><body>
<header class="top"><div class="wrap nav">
<a class="brand" href="?page=home"><span class="brand-icon">🏏</span> CRIC<span>MART</span></a>
<form class="search" method="get"><input type="hidden" name="page" value="search"><input name="q" placeholder="Search cricket gear..." value="<?=h($_GET['q']??'')?>"><button>Search</button></form>
<nav><a href="?page=home">Shop</a><a href="?page=cart">Cart (<?=cart_count()?>)</a>
<?php if(logged_in()): ?><a href="?page=account">My Account</a><a href="?page=logout">Logout</a>
<?php else: ?><a href="?page=login">Login</a><?php endif; ?>
<a href="?page=admin-login">Admin</a></nav></div></header>
<main class="wrap">
<?php if($flash): ?><div class="notice <?=h($flash[1])?>"><?=h($flash[0])?></div><?php endif; ?>
<?php if($error): ?><div class="notice error"><?=h($error)?></div><?php endif; ?>

<?php if($page==='home' || $page==='search'): ?>
<section class="hero"><div><p class="eyebrow">GEAR UP. PLAY HARD.</p><h1>Everything cricket,<br><em>all in one place.</em></h1><p>Explore bats, protective gear, apparel and training essentials.</p><a class="btn" href="#products">Explore products</a></div><div class="hero-art">🏏<span>🏆</span></div></section>
<div class="section-head" id="products"><div><p class="eyebrow">THE COLLECTION</p><h2><?=$page==='search'?'Search results':'Shop cricket essentials'?></h2></div><span class="muted"><?=count($products)?> products</span></div>
<div class="grid">
<?php foreach($products as $p): ?><article class="product-card"><a href="?page=product&id=<?=$p['id']?>"><?=product_visual($p)?></a><div class="product-info"><span class="tag"><?=h($p['category'])?></span><h3><a href="?page=product&id=<?=$p['id']?>"><?=h($p['productName'])?></a></h3><p class="muted"><?=h($p['productDescription'])?></p><div class="price-row"><strong><?=money($p['productPrice'])?></strong><span class="muted"><?=$p['stock']?> in stock</span></div><form method="post"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="add-cart"><input type="hidden" name="product_id" value="<?=$p['id']?>"><button class="btn full" <?=$p['stock']<1?'disabled':''?>>Add to cart</button></form></div></article><?php endforeach; ?>
<?php if(!$products): ?><p>No products found. Try another search.</p><?php endif; ?>
</div>

<?php elseif($page==='product'): ?>
<?php if(!$product): ?><h2>Product not found</h2><?php else: ?>
<div class="detail"><?=product_visual($product, 'detail-art')?><div><span class="tag"><?=h($product['category'])?></span><h1><?=h($product['productName'])?></h1><p class="price"><?=money($product['productPrice'])?></p><p><?=h($product['productDescription'])?></p><p class="muted">Available stock: <?=$product['stock']?></p><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="add-cart"><input type="hidden" name="product_id" value="<?=$product['id']?>"><input type="number" name="quantity" min="1" max="10" value="1"><button class="btn">Add to cart</button></form></div></div>
<?php endif; ?>

<?php elseif($page==='register' || $page==='login'): ?>
<div class="auth"><p class="eyebrow">YOUR CRICKET STORE</p><h1><?=$page==='register'?'Create an account':'Welcome back'?></h1>
<form method="post" class="panel"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="<?=$page?>">
<?php if($page==='register'): ?><label>Full name<input required name="name"></label><label>Phone number<input name="phone" maxlength="15"></label><?php endif; ?>
<label>Email address<input required type="email" name="email"></label><label>Password<input required type="password" name="password" minlength="8"></label>
<button class="btn full"><?=$page==='register'?'Create account':'Sign in'?></button>
<p class="muted"><?=$page==='register'?'Already registered?':'New to Cric-Mart?'?> <a href="?page=<?=$page==='register'?'login':'register'?>"><?=$page==='register'?'Sign in':'Create an account'?></a></p></form></div>

<?php elseif($page==='cart' || $page==='checkout'): ?>
<h1><?=$page==='cart'?'Your shopping cart':'Checkout'?></h1>
<?php if(!$cartRows): ?><div class="panel">Your cart is empty. <a href="?page=home">Browse products</a>.</div><?php else: ?>
<?php if($page==='cart'): ?><form method="post" class="panel"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="update-cart">
<?php foreach($cartRows as $p): ?><div class="cart-row"><span class="cart-emoji"><?=product_icon($p['category'])?></span><div class="grow"><b><?=h($p['productName'])?></b><div class="muted"><?=money($p['productPrice'])?> each</div></div><input class="qty" type="number" min="0" max="10" name="qty[<?=$p['id']?>]" value="<?=$p['qty']?>"><strong><?=money($p['subtotal'])?></strong></div><?php endforeach; ?>
<div class="total">Total <strong><?=money($cartTotal)?></strong></div><button class="btn">Update cart</button> <a class="btn secondary" href="?page=checkout">Proceed to checkout</a></form>
<?php else: ?><div class="checkout-layout"><div class="panel"><h2>Shipping details</h2><form method="post" id="checkout-form"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><label>Full name<input required name="shipping_name" value="<?=h($_SESSION['user_name']??'')?>"></label><label>Phone<input required name="phone" maxlength="20"></label><label>Delivery address<textarea required name="address" rows="4"></textarea></label><p class="muted">Razorpay is in TEST mode; no real money is collected. Cash on Delivery is also available.</p><button type="button" class="btn full" id="razorpay-button">Pay with Razorpay (TEST) · <?=money($cartTotal)?></button><button type="submit" name="action" value="checkout-cod" class="btn secondary full">Place order with Cash on Delivery</button><p class="muted" id="payment-message" role="status"></p></form></div><div class="panel"><h3>Order summary</h3><?php foreach($cartRows as $p): ?><p><?=h($p['productName'])?> × <?=$p['qty']?> <b class="right"><?=money($p['subtotal'])?></b></p><?php endforeach; ?><hr><h2>Total <?=money($cartTotal)?></h2></div></div><?php endif; ?>
<?php endif; ?>

<?php elseif($page==='account'): ?>
<h1>My orders</h1><?php foreach($orders as $o): ?><div class="panel cart-row"><div class="grow"><b>Order #<?=$o['id']?></b><div class="muted"><?=h($o['created_at'])?></div></div><span class="tag"><?=h($o['status'])?></span><strong><?=money($o['total_amount'])?></strong><a href="?page=track&id=<?=$o['id']?>">Track</a></div><?php endforeach; ?>

<?php elseif($page==='track'): ?>
<h1>Track your order</h1><?php if(!$order): ?><div class="panel">Order not found. Sign in with the account used to place it.</div><?php else: ?><div class="panel"><h2>Order #<?=$order['id']?> · <?=h($order['status'])?></h2><p>Total: <?=money($order['total_amount'])?></p><h3>Tracking history</h3><?php foreach($history as $hrow): ?><p>● <b><?=h($hrow['status'])?></b> — <?=h($hrow['note'])?> <span class="muted"><?=h($hrow['created_at'])?></span></p><?php endforeach; ?></div><?php endif; ?>

<?php elseif($page==='admin-login'): ?>
<div class="auth"><p class="eyebrow">STORE MANAGEMENT</p><h1>Administrator login</h1><form method="post" class="panel"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="admin-login"><label>Email<input type="email" required name="email"></label><label>Password<input type="password" required name="password"></label><button class="btn full">Sign in to admin</button></form></div>

<?php elseif($page==='admin'): require_admin(); ?>
<div class="section-head"><div><p class="eyebrow">CONTROL CENTRE</p><h1>Admin dashboard</h1></div><a href="?page=admin-logout">Logout</a></div>
<div class="admin-grid"><section class="panel"><h2>Add product</h2><form method="post"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="save-product"><label>Product name<input required name="name"></label><label>Category<select name="category_id"><?php foreach($categories as $c): ?><option value="<?=$c['id']?>"><?=h($c['name'])?></option><?php endforeach; ?></select></label><label>Price<input required type="number" min="1" step=".01" name="price"></label><label>Stock<input required type="number" min="0" name="stock"></label><label>Description<textarea name="description"></textarea></label><button class="btn full">Save product</button></form></section>
<section><div class="panel"><h2>Products</h2><?php foreach($products as $p): ?><p><b><?=h($p['productName'])?></b> · <?=money($p['productPrice'])?> · Stock <?=$p['stock']?></p><?php endforeach; ?></div><div class="panel"><h2>Recent orders</h2><?php foreach($orders as $o): ?><div class="order-admin"><div><b>#<?=$o['id']?> · <?=h($o['customer'])?></b><div class="muted"><?=money($o['total_amount'])?></div></div><form method="post"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="update-order"><input type="hidden" name="order_id" value="<?=$o['id']?>"><select name="status"><?php foreach(['Placed','Confirmed','Packed','Shipped','Delivered','Cancelled'] as $s): ?><option <?=$o['status']===$s?'selected':''?>><?=$s?></option><?php endforeach; ?></select><button class="btn small">Update</button></form></div><?php endforeach; ?></div></section></div>
<?php endif; ?>
</main>
<footer><div class="wrap footer-inner"><b>CRIC-MART</b><span>Cricket gear. Simple shopping.</span><span>Razorpay test checkout · Cash on Delivery</span></div></footer>
<?php if ($page==='checkout'): ?>
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
(() => { const button=document.getElementById('razorpay-button'), form=document.getElementById('checkout-form'), message=document.getElementById('payment-message'); if(!button||!form)return; const csrf=form.querySelector('[name="csrf"]').value; const say=t=>message.textContent=t;
button.addEventListener('click',async()=>{ if(!form.reportValidity())return; button.disabled=true; say('Creating Razorpay test order…'); const data=new FormData(form); data.set('action','create-razorpay-order');
try { const response=await fetch('?page=checkout',{method:'POST',body:data,credentials:'same-origin'}); const order=await response.json(); if(!response.ok||!order.ok)throw new Error(order.message||'Could not create payment order.');
const options={key:order.key,amount:order.amount,currency:order.currency,name:order.name,description:order.description,order_id:order.order_id,prefill:{name:form.elements.shipping_name.value,contact:form.elements.phone.value},theme:{color:'#173f35'},handler:async result=>{say('Verifying payment on the server…');const verify=new FormData();verify.set('csrf',csrf);verify.set('action','verify-razorpay-payment');verify.set('razorpay_order_id',result.razorpay_order_id);verify.set('razorpay_payment_id',result.razorpay_payment_id);verify.set('razorpay_signature',result.razorpay_signature);const checked=await fetch('?page=checkout',{method:'POST',body:verify,credentials:'same-origin'});const outcome=await checked.json();if(!checked.ok||!outcome.ok)throw new Error(outcome.message||'Payment verification failed.');window.location.href=outcome.redirect;},modal:{ondismiss:()=>{button.disabled=false;say('Payment window closed. Retry or choose COD.');}}}; const checkout=new Razorpay(options); checkout.on('payment.failed',event=>{button.disabled=false;say(event.error?.description||'Test payment failed. Retry or choose COD.');}); checkout.open();
} catch(error){button.disabled=false;say(error.message||'Payment error. Please retry or choose COD.');} }); })();
</script>
<?php endif; ?>

</body></html>
